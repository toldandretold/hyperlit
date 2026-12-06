/**
 * The Three.js scene for the docuverse. Loaded via dynamic import from
 * main.ts AFTER the first data fetch (page shell paints before three's chunk
 * downloads). Rebuilt wholesale when the viewer changes connection layers OR
 * theme — startScene returns a dispose() so main.ts can tear down and
 * re-enter. This module (+ interaction) is the only place three is imported.
 *
 * PALETTE: read from the CSS custom properties on <body> (--dv-node-*,
 * --dv-edge-*, --color-*) — defined in resources/css/pages/docuverse.css and
 * re-tinted per theme by the shared theme files. Recolour there, not here.
 * The one exception: the hypercite SPECTRUM stops (pink → orange → aqua →
 * pink, the reader's hypercite-underline ramp) are read from the brand vars.
 */

import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { RoomEnvironment } from 'three/addons/environments/RoomEnvironment.js';
import type { DocuversePayload, DocNode } from './types';
import { createDocuverseSimulation, initialPositions, nodeRadii, DEFAULT_SPREAD } from './layout';
import type { Simulation } from './forceSim';
import { nodeVisual, edgeFaded, yearExtent, type FocusState, type NodeVisual } from './focusStyle';
import { attachInteraction } from './interaction';

function cssColor(varName: string, fallback: string): THREE.Color {
  const v = getComputedStyle(document.body).getPropertyValue(varName).trim();
  return new THREE.Color(v || fallback);
}

/** The brand spectrum the hypercite underline uses, sampled at t ∈ [0,1]. */
function spectrumAt(t: number, stops: THREE.Color[]): THREE.Color {
  const span = stops.length - 1;
  const seg = Math.min(Math.floor(t * span), span - 1); // clamped in-bounds
  return stops[seg]!.clone().lerp(stops[seg + 1]!, t * span - seg);
}

/**
 * The ship for spaceship mode 🚀 — SPUTNIK: a mirror-polished sphere with
 * seam rings and four long antennae swept back at ~35°, plus one small
 * (gloriously ahistorical) thruster flame. Parented to the CAMERA (third
 * person: it hangs ahead of and below your eye, always framed). `envMap`
 * gives the chrome something to reflect — bare metalness renders black.
 * Returns the group + the exhaust flames so the flight loop can flare them.
 */
function buildShip(spectrum: THREE.Color[], envMap: THREE.Texture): { ship: THREE.Group; flames: THREE.Mesh[] } {
  const ship = new THREE.Group();
  const chrome = new THREE.MeshStandardMaterial({
    color: 0xf2f2f2, metalness: 1, roughness: 0.1, envMap, envMapIntensity: 1.25,
  });

  const body = new THREE.Mesh(new THREE.SphereGeometry(0.95, 48, 32), chrome);
  ship.add(body);

  // Panel seams: a polar ring (the photo's vertical band) + an equatorial one.
  const seamMat = new THREE.MeshStandardMaterial({
    color: 0x888888, metalness: 1, roughness: 0.35, envMap,
  });
  const seamA = new THREE.Mesh(new THREE.TorusGeometry(0.95, 0.012, 8, 72), seamMat);
  seamA.rotation.x = Math.PI / 2; // equator
  const seamB = new THREE.Mesh(new THREE.TorusGeometry(0.95, 0.012, 8, 72), seamMat);
  seamB.rotation.y = Math.PI / 2; // meridian
  ship.add(seamA, seamB);

  // Four whip antennae, swept BACK (+z is the tail here) at ~35° off the
  // flight axis, one per quadrant — the Sputnik silhouette.
  const antennaDirs = [45, 135, 225, 315].map((az) => {
    const a = (az * Math.PI) / 180;
    const sweep = (35 * Math.PI) / 180;
    return new THREE.Vector3(Math.sin(sweep) * Math.cos(a), Math.sin(sweep) * Math.sin(a), Math.cos(sweep)).normalize();
  });
  const ANT_LEN = 7.5;
  antennaDirs.forEach((dir) => {
    const antenna = new THREE.Mesh(new THREE.CylinderGeometry(0.01, 0.022, ANT_LEN, 6), chrome);
    antenna.quaternion.setFromUnitVectors(new THREE.Vector3(0, 1, 0), dir);
    antenna.position.copy(dir.clone().multiplyScalar(0.9 + ANT_LEN / 2 - 0.1));
    ship.add(antenna);
  });

  // The thruster Korolev never fitted: one orange flame + pink core out the
  // back, additive so they GLOW against the void.
  const flames: THREE.Mesh[] = [];
  const flame = new THREE.Mesh(
    new THREE.ConeGeometry(0.22, 1.5, 10),
    new THREE.MeshBasicMaterial({
      color: spectrum[1], transparent: true, opacity: 0.85,
      blending: THREE.AdditiveBlending, depthWrite: false,
    }),
  );
  flame.rotation.x = -Math.PI / 2; // tail out the back (+z)
  flame.position.set(0, 0, 1.9);
  const core = new THREE.Mesh(
    new THREE.ConeGeometry(0.11, 1.0, 8),
    new THREE.MeshBasicMaterial({
      color: spectrum[0], transparent: true, opacity: 0.9,
      blending: THREE.AdditiveBlending, depthWrite: false,
    }),
  );
  core.rotation.x = -Math.PI / 2;
  core.position.set(0, 0, 1.65);
  ship.add(flame, core);
  flames.push(flame, core);

  // Third-person seat: ahead of and below the camera eye, antennae trailing.
  ship.position.set(0, -2.3, -11);
  ship.visible = false; // fly mode only
  return { ship, flames };
}

/**
 * Settled layouts survive a theme rebuild (same payload object) so switching
 * theme doesn't re-run several seconds of simulation.
 */
let layoutCache: { payload: DocuversePayload; shared: boolean; spread: number; positions: Float32Array } | null = null;

const FADE_TOWARD_BG = 0.86; // how far a faded colour sinks into the background
const LIT_SCALE = 1.35;
const FOCUS_SCALE = 1.6;
const HALO_SCALE = 2.1;

export function startScene(stage: HTMLElement, payload: DocuversePayload): () => void {
  const nodes = payload.nodes;
  const n = nodes.length;
  const indexOf = new Map(nodes.map((nd, i) => [nd.id, i]));
  // Guard: edges whose endpoint didn't resolve to a readable node are dropped.
  const edges = payload.edges.filter((e) => indexOf.has(e.source) && indexOf.has(e.target));
  const radii = nodeRadii(payload);

  const sharedBox = document.getElementById('dv-shared') as HTMLInputElement | null;
  const spreadEl = document.getElementById('dv-spread') as HTMLInputElement | null;
  const currentSpread = (): number => Number(spreadEl?.value ?? DEFAULT_SPREAD) || DEFAULT_SPREAD;
  const citationLinesBox = document.getElementById('dv-citation-lines') as HTMLInputElement | null;
  const fadeBox = document.getElementById('dv-fade') as HTMLInputElement | null;
  const yearMinEl = document.getElementById('dv-year-min') as HTMLInputElement | null;
  const yearMaxEl = document.getElementById('dv-year-max') as HTMLInputElement | null;
  const yearLabel = document.getElementById('dv-year-label');
  const layoutStatus = document.getElementById('dv-layout-status');
  const journalCount = document.getElementById('dv-journal-count');

  const cached = layoutCache && layoutCache.payload === payload && layoutCache.shared === !!sharedBox?.checked
    && layoutCache.spread === currentSpread()
    ? layoutCache.positions
    : null;
  const positions = new Float32Array(cached ?? initialPositions(payload));

  // Theme-resolved palette (re-read on every scene build — a theme switch
  // rebuilds the scene from the cached payload, see main.ts).
  const textColor = cssColor('--color-text', '#cbcccc');
  const bgColor = cssColor('--color-background', '#221f20');
  const KIND_COLORS: Record<DocNode['kind'], THREE.Color> = {
    held: cssColor('--dv-node-held', '#4EACAE'),
    book: cssColor('--dv-node-book', '#EE4A95'),
    canonical: cssColor('--dv-node-canonical', '#EF8D34'),
  };
  // The hypercite underline's ramp: pink → orange → aqua → pink.
  const SPECTRUM = [
    cssColor('--hyperlit-pink', '#EE4A95'),
    cssColor('--hyperlit-orange', '#EF8D34'),
    cssColor('--hyperlit-aqua', '#4EACAE'),
    cssColor('--hyperlit-pink', '#EE4A95'),
  ];
  const haloColor = cssColor('--hyperlit-aqua', '#4EACAE');
  const selectColor = new THREE.Color(0xffcc33);

  const scene = new THREE.Scene();
  scene.background = bgColor;

  const extent = (): { center: THREE.Vector3; radius: number } => {
    const box = new THREE.Box3();
    const v = new THREE.Vector3();
    for (let i = 0; i < n; i++) box.expandByPoint(v.set(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!));
    const sphere = box.getBoundingSphere(new THREE.Sphere());
    return { center: sphere.center, radius: Math.max(20, sphere.radius) };
  };

  const camera = new THREE.PerspectiveCamera(55, stage.clientWidth / stage.clientHeight, 0.1, 6000);
  const startExtent = extent();
  camera.position.set(startExtent.center.x, startExtent.center.y + startExtent.radius * 0.3, startExtent.center.z + startExtent.radius * 2.2);

  const renderer = new THREE.WebGLRenderer({ antialias: true });
  renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
  renderer.setSize(stage.clientWidth, stage.clientHeight);
  stage.appendChild(renderer.domElement);

  const controls = new OrbitControls(camera, renderer.domElement);
  controls.enableDamping = true;
  controls.rotateSpeed = 0.55; // gentler than default — less lurch per drag
  controls.target.copy(startExtent.center);
  // Once the viewer grabs the camera, settling must not yank it back.
  let userMovedCamera = false;
  const onControlStart = (): void => { userMovedCamera = true; };
  controls.addEventListener('start', onControlStart);

  scene.add(new THREE.AmbientLight(0xffffff, 0.7));
  const dir = new THREE.DirectionalLight(0xffffff, 1.2);
  dir.position.set(60, 120, 100);
  scene.add(dir);

  // ── Focus / fade state ──
  // /3d/j/{slug}: the journal's articles are LIT (full colour, enlarged, a
  // glow shell) and, with "Fade others" on, the rest of the docuverse ghosts
  // toward the background. The year slider fades independently.
  const focusSet = new Set(payload.focusSet ?? []);
  const years = yearExtent(nodes);
  const focus: FocusState = { focusSet, fadeOthers: fadeBox?.checked ?? true, yearMin: null, yearMax: null };
  let visuals: NodeVisual[] = nodes.map((nd) => nodeVisual(nd, focus));
  let selected: number | null = null;

  if (journalCount) {
    journalCount.textContent = focusSet.size > 0
      ? `${focusSet.size.toLocaleString()} of this journal’s articles on the map`
      : 'None of this journal’s articles are connected on the selected layers.';
  }

  // ── Nodes: ONE instanced mesh (per-instance colour + matrix) ──
  const nodeMesh = new THREE.InstancedMesh(
    new THREE.SphereGeometry(1, 16, 12),
    new THREE.MeshStandardMaterial({ roughness: 0.55, metalness: 0.1 }),
    Math.max(1, n),
  );
  nodeMesh.count = n;
  nodeMesh.instanceMatrix.setUsage(THREE.DynamicDrawUsage);
  scene.add(nodeMesh);

  const memberIdx = nodes.map((nd, i) => (focusSet.has(nd.id) ? i : -1)).filter((i) => i >= 0);
  const haloMesh = new THREE.InstancedMesh(
    new THREE.SphereGeometry(1, 16, 12),
    new THREE.MeshBasicMaterial({
      color: haloColor,
      transparent: true,
      opacity: 0.3,
      side: THREE.BackSide, // a shell seen from inside reads as a soft rim
      depthWrite: false,
    }),
    Math.max(1, memberIdx.length),
  );
  haloMesh.count = memberIdx.length;
  haloMesh.instanceMatrix.setUsage(THREE.DynamicDrawUsage);
  scene.add(haloMesh);

  const scaleOf = (i: number): number => {
    const nd = nodes[i]!;
    if (nd.id === payload.focus) return radii[i]! * FOCUS_SCALE;
    return radii[i]! * (visuals[i]!.state === 'lit' ? LIT_SCALE : 1);
  };

  // ── Edges: hypercites carry the brand SPECTRUM (subdivided segments with
  // vertex colours marching through the ramp); citations are flat lines.
  // Both are vertex-coloured so a faded edge can sink into the background.
  const SPECTRUM_SEGS = 16;
  const hcEdges = edges.filter((e) => e.kind === 'hypercite');
  const ctEdges = edges.filter((e) => e.kind !== 'hypercite');
  const hcPos = new Float32Array(hcEdges.length * SPECTRUM_SEGS * 6);
  const hcCol = new Float32Array(hcEdges.length * SPECTRUM_SEGS * 6);
  const ctPos = new Float32Array(ctEdges.length * 6);
  const ctCol = new Float32Array(ctEdges.length * 6);
  const hcGeo = new THREE.BufferGeometry();
  hcGeo.setAttribute('position', new THREE.BufferAttribute(hcPos, 3).setUsage(THREE.DynamicDrawUsage));
  hcGeo.setAttribute('color', new THREE.BufferAttribute(hcCol, 3));
  const ctGeo = new THREE.BufferGeometry();
  ctGeo.setAttribute('position', new THREE.BufferAttribute(ctPos, 3).setUsage(THREE.DynamicDrawUsage));
  ctGeo.setAttribute('color', new THREE.BufferAttribute(ctCol, 3));
  if (hcEdges.length) {
    scene.add(new THREE.LineSegments(
      hcGeo,
      new THREE.LineBasicMaterial({ vertexColors: true, transparent: true, opacity: 0.9 }),
    ));
  }
  // Both citation kinds draw identically — the verified/auto split is an API
  // detail, not a visual one (users read "citation" as one thing).
  const citationColor = cssColor('--dv-edge-citation', '#4EACAE');
  // Citation LINES are off by default: citations still shape the map (they
  // are springs in the layout), but 25k flat lines bury the hypercites — the
  // passage-level links that are the point. "Draw citation lines" shows them.
  const citationLines = new THREE.LineSegments(
    ctGeo,
    new THREE.LineBasicMaterial({ vertexColors: true, transparent: true, opacity: 0.55 }),
  );
  citationLines.visible = !!citationLinesBox?.checked;
  if (ctEdges.length) scene.add(citationLines);
  const onCitationLinesChange = (): void => {
    citationLines.visible = !!citationLinesBox?.checked;
  };
  citationLinesBox?.addEventListener('change', onCitationLinesChange);
  const hcIdx = hcEdges.map((e) => [indexOf.get(e.source)!, indexOf.get(e.target)!] as const);
  const ctIdx = ctEdges.map((e) => [indexOf.get(e.source)!, indexOf.get(e.target)!] as const);

  const m4 = new THREE.Matrix4();
  const q = new THREE.Quaternion();
  const vPos = new THREE.Vector3();
  const vScale = new THREE.Vector3();

  /** Push the current `positions` into every GPU buffer. */
  const updatePositions = (): void => {
    for (let i = 0; i < n; i++) {
      const s = scaleOf(i);
      m4.compose(vPos.set(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!), q, vScale.set(s, s, s));
      nodeMesh.setMatrixAt(i, m4);
    }
    nodeMesh.instanceMatrix.needsUpdate = true;
    nodeMesh.computeBoundingSphere(); // raycasting culls against it
    memberIdx.forEach((i, h) => {
      const s = visuals[i]!.halo ? radii[i]! * LIT_SCALE * HALO_SCALE : 0;
      m4.compose(vPos.set(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!), q, vScale.set(s, s, s));
      haloMesh.setMatrixAt(h, m4);
    });
    haloMesh.instanceMatrix.needsUpdate = true;
    haloMesh.computeBoundingSphere();

    hcIdx.forEach(([a, b], k) => {
      const ax = positions[a * 3]!, ay = positions[a * 3 + 1]!, az = positions[a * 3 + 2]!;
      const dx = positions[b * 3]! - ax, dy = positions[b * 3 + 1]! - ay, dz = positions[b * 3 + 2]! - az;
      for (let sgm = 0; sgm < SPECTRUM_SEGS; sgm++) {
        const t0 = sgm / SPECTRUM_SEGS;
        const t1 = (sgm + 1) / SPECTRUM_SEGS;
        const o = (k * SPECTRUM_SEGS + sgm) * 6;
        hcPos[o] = ax + dx * t0; hcPos[o + 1] = ay + dy * t0; hcPos[o + 2] = az + dz * t0;
        hcPos[o + 3] = ax + dx * t1; hcPos[o + 4] = ay + dy * t1; hcPos[o + 5] = az + dz * t1;
      }
    });
    hcGeo.attributes.position!.needsUpdate = true;
    hcGeo.computeBoundingSphere();
    ctIdx.forEach(([a, b], k) => {
      const o = k * 6;
      ctPos[o] = positions[a * 3]!; ctPos[o + 1] = positions[a * 3 + 1]!; ctPos[o + 2] = positions[a * 3 + 2]!;
      ctPos[o + 3] = positions[b * 3]!; ctPos[o + 4] = positions[b * 3 + 1]!; ctPos[o + 5] = positions[b * 3 + 2]!;
    });
    ctGeo.attributes.position!.needsUpdate = true;
    ctGeo.computeBoundingSphere();
  };

  /** Recolour everything from the current focus/year/selection state. */
  const tmp = new THREE.Color();
  const applyStyles = (): void => {
    visuals = nodes.map((nd) => nodeVisual(nd, focus));
    nodes.forEach((nd, i) => {
      const base = nd.id === payload.focus ? textColor : (KIND_COLORS[nd.kind] ?? textColor);
      tmp.copy(base);
      if (visuals[i]!.state === 'faded') tmp.lerp(bgColor, FADE_TOWARD_BG);
      if (i === selected) tmp.copy(selectColor);
      nodeMesh.setColorAt(i, tmp);
    });
    if (nodeMesh.instanceColor) nodeMesh.instanceColor.needsUpdate = true;

    hcIdx.forEach(([a, b], k) => {
      const faded = edgeFaded(visuals[a]!, visuals[b]!, focus);
      for (let sgm = 0; sgm < SPECTRUM_SEGS; sgm++) {
        const o = (k * SPECTRUM_SEGS + sgm) * 6;
        [sgm / SPECTRUM_SEGS, (sgm + 1) / SPECTRUM_SEGS].forEach((t, end) => {
          tmp.copy(spectrumAt(t, SPECTRUM));
          if (faded) tmp.lerp(bgColor, FADE_TOWARD_BG);
          hcCol[o + end * 3] = tmp.r; hcCol[o + end * 3 + 1] = tmp.g; hcCol[o + end * 3 + 2] = tmp.b;
        });
      }
    });
    hcGeo.attributes.color!.needsUpdate = true;
    ctIdx.forEach(([a, b], k) => {
      tmp.copy(citationColor);
      if (edgeFaded(visuals[a]!, visuals[b]!, focus)) tmp.lerp(bgColor, FADE_TOWARD_BG);
      for (let end = 0; end < 2; end++) {
        const o = k * 6 + end * 3;
        ctCol[o] = tmp.r; ctCol[o + 1] = tmp.g; ctCol[o + 2] = tmp.b;
      }
    });
    ctGeo.attributes.color!.needsUpdate = true;
    updatePositions(); // lit scale + halo visibility ride the matrices
  };
  applyStyles();

  // ── Framing: open on the lit patch (journal) or the whole map ──
  const frame = (): void => {
    const lit = memberIdx.length ? memberIdx : null;
    const center = new THREE.Vector3();
    let radius: number;
    if (lit) {
      const v = new THREE.Vector3();
      lit.forEach((i) => center.add(v.set(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!)));
      center.divideScalar(lit.length);
      radius = 0;
      lit.forEach((i) => {
        radius = Math.max(radius, center.distanceTo(v.set(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!)));
      });
      radius = Math.max(30, radius);
    } else {
      const ext = extent();
      center.copy(ext.center);
      radius = ext.radius;
    }
    controls.target.copy(center);
    camera.position.set(center.x, center.y + radius * 0.3, center.z + radius * 2.2);
    controls.update();
  };

  // ── Layout: stream the simulation from a worker (main-thread fallback) ──
  let worker: Worker | null = null;
  let mainSim: Simulation | null = null;
  let pendingFrame: Float32Array | null = null;
  let pendingDone = false;
  let firstSettle = !cached;
  let onSettled: (() => void) | null = null; // set once view controls exist

  const setLayoutStatus = (text: string | null): void => {
    if (!layoutStatus) return;
    layoutStatus.textContent = text ?? '';
    layoutStatus.hidden = !text;
  };

  const runLayout = (start: Float32Array | undefined, alpha: number | undefined): void => {
    worker?.terminate();
    worker = null;
    mainSim = null;
    pendingFrame = null;
    pendingDone = false;
    const shared = !!sharedBox?.checked;
    const spread = currentSpread();
    setLayoutStatus('Settling…');
    try {
      worker = new Worker(new URL('./layoutWorker.ts', import.meta.url), { type: 'module' });
      worker.onmessage = (event: MessageEvent<{ positions: Float32Array; done: boolean }>): void => {
        pendingFrame = event.data.positions;
        if (event.data.done) pendingDone = true;
      };
      worker.onerror = (): void => {
        // A worker that can't load (CSP, old browser) → settle on the main thread.
        worker?.terminate();
        worker = null;
        mainSim = createDocuverseSimulation(payload, { shared, spread }, start ?? positions.slice(), alpha !== undefined ? { alpha } : undefined);
      };
      worker.postMessage({ payload, shared, spread, start, alpha });
    } catch {
      mainSim = createDocuverseSimulation(payload, { shared, spread }, start, alpha !== undefined ? { alpha } : undefined);
    }
  };

  const stepLayout = (): void => {
    if (mainSim) {
      const t0 = performance.now();
      while (!mainSim.done && performance.now() - t0 < 12) mainSim.tick();
      positions.set(mainSim.positions);
      updatePositions();
      if (mainSim.done) {
        mainSim = null;
        pendingDone = true;
      }
    } else if (pendingFrame) {
      positions.set(pendingFrame);
      pendingFrame = null;
      updatePositions();
    }
    if (pendingDone && !pendingFrame) {
      pendingDone = false;
      worker?.terminate();
      worker = null;
      layoutCache = { payload, shared: !!sharedBox?.checked, spread: currentSpread(), positions: positions.slice() };
      setLayoutStatus(null);
      onSettled?.();
    }
  };

  if (!cached) runLayout(undefined, undefined);
  else setLayoutStatus(null);

  // "Shared-reference pull": re-settle FROM WHERE THE NODES ARE, so the
  // viewer watches them slide into the new arrangement (not an explosion).
  const onSharedChange = (): void => runLayout(positions.slice(), 0.6);
  sharedBox?.addEventListener('change', onSharedChange);
  // Spread re-settles in place too; 'change' (on release), not 'input', so a
  // drag doesn't restart the simulation on every pixel.
  spreadEl?.addEventListener('change', onSharedChange);

  const onFadeChange = (): void => {
    focus.fadeOthers = !!fadeBox?.checked;
    applyStyles();
  };
  fadeBox?.addEventListener('change', onFadeChange);

  // Year range: two sliders over the map's own extent; fading only, no relayout.
  const syncYear = (): void => {
    if (!yearMinEl || !yearMaxEl || !years) return;
    let lo = Number(yearMinEl.value);
    let hi = Number(yearMaxEl.value);
    if (lo > hi) [lo, hi] = [hi, lo];
    focus.yearMin = lo <= years.min ? null : lo;
    focus.yearMax = hi >= years.max ? null : hi;
    if (yearLabel) yearLabel.textContent = `${lo} – ${hi}`;
    applyStyles();
  };
  if (yearMinEl && yearMaxEl) {
    const wrap = yearMinEl.closest<HTMLElement>('.dv-years');
    if (years && years.max > years.min) {
      if (wrap) wrap.hidden = false;
      [yearMinEl, yearMaxEl].forEach((el) => {
        el.min = String(years.min);
        el.max = String(years.max);
      });
      // Keep a previous choice across theme rebuilds when it still fits.
      if (!yearMinEl.dataset.touched) yearMinEl.value = String(years.min);
      if (!yearMaxEl.dataset.touched) yearMaxEl.value = String(years.max);
      syncYear();
    } else if (wrap) {
      wrap.hidden = true;
    }
  }
  const onYearInput = (event: Event): void => {
    (event.target as HTMLInputElement).dataset.touched = '1';
    syncYear();
  };
  yearMinEl?.addEventListener('input', onYearInput);
  yearMaxEl?.addEventListener('input', onYearInput);

  const detachInteraction = attachInteraction({
    stage,
    camera,
    renderer,
    nodeMesh,
    nodes,
    onSelect: (index) => {
      selected = index;
      applyStyles();
    },
  });

  // ── Spaceship mode 🚀 ──
  // Orbit makes you a satellite around a fixed point — flying makes you a
  // reader loose in the docuverse. Pointer lock steers (mouse = look), WASD
  // (or arrows) thrusts in camera space, Space/C rise and sink, Shift boosts,
  // scroll trims cruise speed, Esc drops you back into orbit.
  const ORBIT_HINT = 'drag to orbit · scroll to zoom · right-drag to pan';
  const FLY_HINT = 'arrows steer · W thrusts · space boosts · A/D strafe · scroll speed · esc exits';
  const flyBtn = document.getElementById('dv-fly');
  const hintEl = document.getElementById('dv-controls-hint');
  const touchUi = document.getElementById('dv-fly-touch');
  const fly = {
    active: false,
    keys: new Set<string>(),
    euler: new THREE.Euler(0, 0, 0, 'YXZ'),
    speed: 45, // scene units / second (a settled prod map is ~300 across)
    yawVel: 0, // smoothed steering rate — banks the ship
    pitchVel: 0,
  };
  // The touch flight deck (thrust/boost buttons + joystick) feeds these.
  const touch = { thrust: false, boost: false, joyX: 0, joyY: 0 };

  // The ship rides as a CHILD of the camera (third person, always framed);
  // the camera must be in the scene graph for its children to render.
  // RoomEnvironment → PMREM gives Sputnik's chrome its studio reflections.
  scene.add(camera);
  const pmrem = new THREE.PMREMGenerator(renderer);
  const envTex = pmrem.fromScene(new RoomEnvironment(), 0.04).texture;
  pmrem.dispose();
  const { ship, flames } = buildShip(SPECTRUM, envTex);
  camera.add(ship);

  // Pointer lock is the good path (mouse = stick). Where it's unavailable or
  // refused (iPads, headless, odd browsers) fly mode still works: hold-drag
  // steers instead ("manual" mode), Esc or the 🚀 button exits either way.
  let manualFly = false;
  let dragSteer = false;

  const setFlyActive = (on: boolean): void => {
    fly.active = on;
    ship.visible = on;
    controls.enabled = !on;
    if (on) {
      fly.euler.setFromQuaternion(camera.quaternion); // take over from wherever orbit left you
    } else {
      manualFly = false;
      dragSteer = false;
      fly.keys.clear();
      touch.thrust = false;
      touch.boost = false;
      touch.joyX = 0;
      touch.joyY = 0;
      // Re-anchor orbit on the NEAREST WORK, not a blind point ahead — landing
      // in empty space left scroll-zoom dollying toward nothing (felt broken).
      let nearest: THREE.Vector3 | null = null;
      let best = Infinity;
      for (let i = 0; i < n; i++) {
        const p = new THREE.Vector3(positions[i * 3]!, positions[i * 3 + 1]!, positions[i * 3 + 2]!);
        const d = p.distanceToSquared(camera.position);
        if (d < best) {
          best = d;
          nearest = p;
        }
      }
      controls.target.copy(
        nearest ?? camera.position.clone().add(camera.getWorldDirection(new THREE.Vector3()).multiplyScalar(60)),
      );
      controls.update();
    }
    stage.dataset.mode = on ? 'fly' : 'orbit'; // interaction.ts skips picking mid-flight
    flyBtn?.setAttribute('aria-pressed', String(on));
    // The touch flight deck appears only mid-flight on coarse pointers.
    if (touchUi) {
      touchUi.hidden = !(on && !!window.matchMedia?.('(pointer: coarse)').matches);
    }
    if (hintEl) {
      hintEl.textContent = on
        ? (manualFly ? FLY_HINT.replace('arrows steer', 'drag or arrows steer') : FLY_HINT)
        : ORBIT_HINT;
    }
  };
  const enterFly = (): void => {
    if (fly.active) {
      // 🚀 again = land.
      if (document.pointerLockElement === renderer.domElement) document.exitPointerLock?.();
      else setFlyActive(false);
      return;
    }
    if (renderer.domElement.requestPointerLock) {
      // Some browsers reject the PROMISE without firing pointerlockerror
      // (iOS: "root document not valid for pointer lock") — catch both paths.
      const req = renderer.domElement.requestPointerLock() as Promise<void> | undefined;
      req?.catch?.(() => onLockError());
      // pointerlockchange flips us active; pointerlockerror falls back below.
    } else {
      manualFly = true;
      setFlyActive(true);
    }
  };
  const onLockError = (): void => {
    if (fly.active) return; // promise-catch AND event both fired — once is enough
    manualFly = true;
    setFlyActive(true);
  };
  const onLockChange = (): void => {
    const locked = document.pointerLockElement === renderer.domElement;
    if (!locked && manualFly) return; // manual mode doesn't ride lock state
    setFlyActive(locked);
  };
  const onFlyLook = (event: MouseEvent): void => {
    if (!fly.active) return;
    if (manualFly && !dragSteer) return; // manual mode steers only while held
    fly.euler.y -= event.movementX * 0.0022;
    fly.euler.x -= event.movementY * 0.0022;
    fly.euler.x = Math.max(-Math.PI / 2 + 0.01, Math.min(Math.PI / 2 - 0.01, fly.euler.x));
    camera.quaternion.setFromEuler(fly.euler);
    fly.yawVel += event.movementX; // feeds the ship's bank
    fly.pitchVel += event.movementY;
  };
  const onDragStart = (): void => {
    if (fly.active && manualFly) dragSteer = true;
  };
  const onDragEnd = (): void => {
    dragSteer = false;
  };
  const onFlyEscape = (event: KeyboardEvent): void => {
    if (event.key === 'Escape' && fly.active && manualFly) setFlyActive(false);
  };
  const onFlyKey = (down: boolean) => (event: KeyboardEvent): void => {
    if (!fly.active) return;
    fly.keys[down ? 'add' : 'delete'](event.code);
    if (down && ['KeyW', 'KeyA', 'KeyD', 'Space', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.code)) {
      event.preventDefault(); // no page scroll on Space/arrows
    }
  };
  const onFlyWheel = (event: WheelEvent): void => {
    if (!fly.active) return;
    event.preventDefault();
    fly.speed = Math.min(400, Math.max(8, fly.speed * (event.deltaY > 0 ? 0.85 : 1.18)));
  };
  const STEER_RATE = 1.5; // rad/s at full arrow/stick deflection
  const flyStep = (dt: number, elapsed: number): void => {
    if (!fly.active) return;
    const k = fly.keys;

    // ── Steering: arrows or the touch joystick (mouse still steers when
    // pointer-locked, via onFlyLook). No backwards — you fly like a ship.
    const yawIn = (k.has('ArrowLeft') ? 1 : 0) - (k.has('ArrowRight') ? 1 : 0) - touch.joyX;
    const pitchIn = (k.has('ArrowUp') ? 1 : 0) - (k.has('ArrowDown') ? 1 : 0) + touch.joyY;
    if (yawIn !== 0 || pitchIn !== 0) {
      fly.euler.y += yawIn * STEER_RATE * dt;
      fly.euler.x += pitchIn * STEER_RATE * 0.8 * dt;
      fly.euler.x = Math.max(-Math.PI / 2 + 0.01, Math.min(Math.PI / 2 - 0.01, fly.euler.x));
      camera.quaternion.setFromEuler(fly.euler);
    }

    // ── Thrust: W (or the touch button); SPACE is the boost — alone it
    // punches it (boosted thrust), held with W it triples the burn.
    const boosting = k.has('Space') || k.has('ShiftLeft') || k.has('ShiftRight') || touch.boost;
    const thrust = k.has('KeyW') || k.has('Space') || touch.thrust ? 1 : 0;
    const strafe = (k.has('KeyD') ? 1 : 0) - (k.has('KeyA') ? 1 : 0);
    const dir = new THREE.Vector3(strafe, 0, -thrust);
    if (dir.lengthSq() > 0) {
      dir.normalize().applyQuaternion(camera.quaternion);
      camera.position.addScaledVector(dir, fly.speed * (boosting ? 3 : 1) * dt);
    }

    // ── Ship theatre ──
    // Bank into turns (mouse rate + arrow/stick + strafe), pitch with the
    // stick; smoothed so it swings, not snaps.
    fly.yawVel *= 0.88;
    fly.pitchVel *= 0.88;
    const targetRoll = -fly.yawVel * 0.012 + yawIn * 0.45 - strafe * 0.45;
    const targetPitch = -fly.pitchVel * 0.006 - pitchIn * 0.22 + thrust * 0.06;
    ship.rotation.z += (targetRoll - ship.rotation.z) * Math.min(1, dt * 8);
    ship.rotation.x += (targetPitch - ship.rotation.x) * Math.min(1, dt * 8);

    // Fire the jets: idle simmer normally, long roaring flame under thrust,
    // longer again on boost, with a fast flicker so it reads as fire.
    const drive = thrust > 0 ? (boosting ? 2.1 : 1.4) : 0.35;
    flames.forEach((flame, i) => {
      const flicker = 1 + 0.22 * Math.sin(elapsed * 41 + i * 2.7) + 0.1 * Math.sin(elapsed * 97 + i);
      flame.scale.set(1, Math.max(0.05, drive * flicker), 1);
      (flame.material as THREE.MeshBasicMaterial).opacity = Math.min(1, 0.55 + drive * 0.3 * flicker);
    });
  };

  // ── Touch flight deck wiring ──
  const joyBase = document.getElementById('dv-joystick');
  const joyKnob = joyBase?.querySelector<HTMLElement>('.dv-joystick-knob') ?? null;
  const onJoyMove = (event: PointerEvent): void => {
    if (!joyBase) return;
    const rect = joyBase.getBoundingClientRect();
    const r = rect.width / 2;
    let dx = event.clientX - (rect.left + r);
    let dy = event.clientY - (rect.top + r);
    const len = Math.hypot(dx, dy);
    const max = r * 0.62; // knob travel
    if (len > max) {
      dx *= max / len;
      dy *= max / len;
    }
    // Deadzone + quadratic response + 0.65 gain: a finger never lands
    // dead-center, and full arrow-rate from first contact hurled the camera
    // off the cluster instantly ("the spheres disappear"). Fine control near
    // center, gentle even at full deflection.
    const shape = (v: number): number => {
      const d = Math.abs(v) < 0.15 ? 0 : v;
      return d * Math.abs(d) * 0.65;
    };
    touch.joyX = shape(dx / max);
    touch.joyY = shape(-dy / max); // stick up = nose up
    if (joyKnob) joyKnob.style.transform = `translate(calc(-50% + ${dx}px), calc(-50% + ${dy}px))`;
  };
  const onJoyStart = (event: PointerEvent): void => {
    joyBase?.setPointerCapture(event.pointerId);
    onJoyMove(event);
  };
  const onJoyEnd = (): void => {
    touch.joyX = 0;
    touch.joyY = 0;
    if (joyKnob) joyKnob.style.transform = 'translate(-50%, -50%)';
  };
  const onJoyDrag = (e: PointerEvent): void => {
    if (joyBase?.hasPointerCapture?.(e.pointerId)) onJoyMove(e);
  };
  joyBase?.addEventListener('pointerdown', onJoyStart);
  joyBase?.addEventListener('pointermove', onJoyDrag);
  joyBase?.addEventListener('pointerup', onJoyEnd);
  joyBase?.addEventListener('pointercancel', onJoyEnd);

  const holdButton = (id: string, set: (on: boolean) => void): Array<[HTMLElement, string, () => void]> => {
    const el = document.getElementById(id);
    if (!el) return [];
    const wired: Array<[HTMLElement, string, () => void]> = [
      [el, 'pointerdown', () => set(true)],
      [el, 'pointerup', () => set(false)],
      [el, 'pointercancel', () => set(false)],
      [el, 'pointerleave', () => set(false)],
    ];
    wired.forEach(([node, evt, fn]) => node.addEventListener(evt, fn));
    return wired;
  };
  const touchButtons = [
    ...holdButton('dv-touch-thrust', (on) => { touch.thrust = on; }),
    ...holdButton('dv-touch-boost', (on) => { touch.boost = on; }),
  ];
  const onTouchExit = (): void => setFlyActive(false);
  document.getElementById('dv-touch-exit')?.addEventListener('click', onTouchExit);

  const flyKeyDown = onFlyKey(true);
  const flyKeyUp = onFlyKey(false);
  flyBtn?.addEventListener('click', enterFly);
  document.addEventListener('pointerlockchange', onLockChange);
  document.addEventListener('pointerlockerror', onLockError);
  document.addEventListener('mousemove', onFlyLook);
  document.addEventListener('keydown', flyKeyDown);
  document.addEventListener('keyup', flyKeyUp);
  document.addEventListener('keydown', onFlyEscape);
  renderer.domElement.addEventListener('mousedown', onDragStart);
  document.addEventListener('mouseup', onDragEnd);
  renderer.domElement.addEventListener('wheel', onFlyWheel, { passive: false });
  setFlyActive(false);

  // ── View controls (the glass pill in the blade) ──
  // Zoom = dolly the camera along its line to the orbit target; reset restores
  // the opening framing. OrbitControls itself covers drag-orbit / scroll-zoom /
  // right-drag-pan (and touch: one-finger orbit, pinch zoom, two-finger pan).
  // Home = the settled framing; captured when the layout comes to rest (or
  // now, when a cached layout was reused).
  let homePos = camera.position.clone();
  let homeTarget = controls.target.clone();
  const captureHome = (): void => {
    homePos = camera.position.clone();
    homeTarget = controls.target.clone();
  };
  onSettled = (): void => {
    if (firstSettle && !userMovedCamera) frame();
    firstSettle = false;
    captureHome();
  };
  if (cached) {
    frame();
    captureHome();
  }
  const dolly = (factor: number) => (): void => {
    camera.position.sub(controls.target).multiplyScalar(factor).add(controls.target);
    controls.update();
  };
  const reset = (): void => {
    camera.position.copy(homePos);
    controls.target.copy(homeTarget);
    controls.update();
  };
  const bindings: Array<[string, () => void]> = [
    ['dv-zoom-in', dolly(0.72)],
    ['dv-zoom-out', dolly(1.4)],
    ['dv-reset', reset],
  ];
  bindings.forEach(([id, fn]) => document.getElementById(id)?.addEventListener('click', fn));

  const onResize = (): void => {
    camera.aspect = stage.clientWidth / stage.clientHeight;
    camera.updateProjectionMatrix();
    renderer.setSize(stage.clientWidth, stage.clientHeight);
  };
  window.addEventListener('resize', onResize);

  const clock = new THREE.Clock();
  renderer.setAnimationLoop(() => {
    if (document.hidden) return;
    const dt = Math.min(clock.getDelta(), 0.1); // clamp tab-switch jumps
    stepLayout();
    if (fly.active) {
      flyStep(dt, clock.elapsedTime);
    } else {
      controls.update();
    }
    renderer.render(scene, camera);
  });

  // Teardown for layer-change / theme-change rebuilds.
  return () => {
    renderer.setAnimationLoop(null);
    worker?.terminate();
    worker = null;
    mainSim = null;
    setLayoutStatus(null);
    controls.removeEventListener('start', onControlStart);
    sharedBox?.removeEventListener('change', onSharedChange);
    spreadEl?.removeEventListener('change', onSharedChange);
    citationLinesBox?.removeEventListener('change', onCitationLinesChange);
    fadeBox?.removeEventListener('change', onFadeChange);
    yearMinEl?.removeEventListener('input', onYearInput);
    yearMaxEl?.removeEventListener('input', onYearInput);
    window.removeEventListener('resize', onResize);
    bindings.forEach(([id, fn]) => document.getElementById(id)?.removeEventListener('click', fn));
    flyBtn?.removeEventListener('click', enterFly);
    document.removeEventListener('pointerlockchange', onLockChange);
    document.removeEventListener('pointerlockerror', onLockError);
    document.removeEventListener('mousemove', onFlyLook);
    document.removeEventListener('keydown', flyKeyDown);
    document.removeEventListener('keyup', flyKeyUp);
    document.removeEventListener('keydown', onFlyEscape);
    renderer.domElement.removeEventListener('mousedown', onDragStart);
    document.removeEventListener('mouseup', onDragEnd);
    renderer.domElement.removeEventListener('wheel', onFlyWheel);
    joyBase?.removeEventListener('pointerdown', onJoyStart);
    joyBase?.removeEventListener('pointermove', onJoyDrag);
    joyBase?.removeEventListener('pointerup', onJoyEnd);
    joyBase?.removeEventListener('pointercancel', onJoyEnd);
    touchButtons.forEach(([node, evt, fn]) => node.removeEventListener(evt, fn));
    document.getElementById('dv-touch-exit')?.removeEventListener('click', onTouchExit);
    if (document.pointerLockElement === renderer.domElement) {
      document.exitPointerLock?.();
    }
    setFlyActive(false);
    envTex.dispose();
    detachInteraction();
    controls.dispose();
    scene.traverse((obj) => {
      const mesh = obj as THREE.Mesh;
      if (mesh.geometry) mesh.geometry.dispose();
      const mat = mesh.material as THREE.Material | THREE.Material[] | undefined;
      if (Array.isArray(mat)) mat.forEach((m) => m.dispose());
      else mat?.dispose();
    });
    renderer.dispose();
    renderer.domElement.remove();
  };
}
