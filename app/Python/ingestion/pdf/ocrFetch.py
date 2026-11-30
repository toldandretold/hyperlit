"""Phase ⓪ — Mistral OCR acquisition: fetch the OCR JSON (chunking PDFs over the 50MB API limit), then the chunk/segment renumbering that stitches multi-chunk responses back into one page sequence."""
import sys
import os
import json
import re
import time
import argparse
import base64
import io
import zlib
from pathlib import Path
from statistics import median
from mistralai.client import Mistral
from pypdf import PdfReader, PdfWriter
from pypdf.generic import BooleanObject, NameObject, NumberObject

from ingestion.pdf.pdf_shared import *  # noqa: F401,F403

MISTRAL_MAX_BYTES = 50 * 1024 * 1024


CHUNK_TARGET_BYTES = 40 * 1024 * 1024


# An image XObject bigger than this is not a page scan — it is a scanning mistake, and
# Mistral's document parser REJECTS the whole file over it with a 400 that says nothing
# about images: {"message": "Document is not a valid PDF.", "code": "3740"}. Book a22004
# (a 2004 Distiller/PageMaker journal PDF) carried four CCITT stencil masks of 131–257
# megapixels — ~1200dpi scans of figures — and failed all three job attempts on that 400
# while pypdf read the file perfectly. Bisection proved it: drop the giant image's draw
# op and the same page OCRs fine; drop the ordinary photo next to it instead and it still
# fails. 40MP is the separator that leaves real scans alone — a 600dpi full-page letter
# scan is 5100x6600 = 34MP, so nothing legitimate crosses this line.
MAX_IMAGE_PIXELS = 40_000_000

# Downsample target for an oversized image (long edge). Far above what OCR needs, and
# small enough that the re-encoded page stays well inside the chunking thresholds.
NORMALIZED_IMAGE_MAX_DIM = 2500

# Hard ceiling on what we will DECODE. Pillow expands a 1-bit mask to a byte per pixel,
# so the 257MP mask above peaks at ~584MB RSS — on the 2GB/1-CPU production box that is
# most of the free memory, and an OOM-killed python is just another mysterious import
# failure. Above this we drop the image to a 1x1 blank instead of decoding it: the figure
# is lost, the book converts. Below it we downsample and keep the figure.
MAX_DECODE_PIXELS = 300_000_000

# Measured peak RSS per source pixel for the decode+resize (584MB for 257MP ≈ 2.3), rounded
# up. Used to price a decode against the memory actually free right now.
DECODE_BYTES_PER_PIXEL = 2.5


def _decode_budget_pixels():
    """How many pixels we can afford to decode right now, in pixels.

    The static MAX_DECODE_PIXELS ceiling assumes a machine with room. Production is a 2GB
    box that also runs the queue worker, so "how big is the image" is the wrong question on
    its own — "is there memory for it" is the real one. On Linux we price the decode against
    MemAvailable and spend at most half of it; elsewhere (dev macs, where nothing is at
    stake) the static ceiling stands. Coming in under budget means we downsample and keep
    the figure; over it we blank that one image rather than risk the OOM killer taking the
    whole import with it.
    """
    try:
        with open("/proc/meminfo", encoding="utf-8") as f:
            for line in f:
                if line.startswith("MemAvailable:"):
                    available_bytes = int(line.split()[1]) * 1024
                    break
            else:
                return MAX_DECODE_PIXELS
    except (OSError, ValueError, IndexError):
        return MAX_DECODE_PIXELS
    affordable = int((available_bytes * 0.5) / DECODE_BYTES_PER_PIXEL)
    return max(0, min(MAX_DECODE_PIXELS, affordable))


# PDFs at or under this size skip the upload+signed-url round-trip and are sent
# inline as a base64 data-URL. That middle step ("get a signed URL for the file I
# just uploaded") is the one subject to Mistral's eventual-consistency lag — it can
# 404 with "No file matches the given query" before the upload has propagated across
# their backend. Inline delivery has no stored file to become queryable, so it cannot
# hit that failure at all. Kept conservative: base64 inflates bytes ~33%, so 8MB → ~11MB
# of request body, well under Mistral's inline-body ceiling. Larger files must still
# upload (base64 would blow the request-size limit).
INLINE_MAX_BYTES = 8 * 1024 * 1024


def _get_signed_url_with_retry(client, file_id, expiry=1, attempts=6):
    """Fetch a signed URL for a just-uploaded file, retrying on a transient 404.

    Mistral's `files.upload` returns before the new file is consistently queryable,
    so an immediate `get_signed_url` can 404 with "No file matches the given query"
    even though the upload succeeded. That's eventual-consistency, not a real miss —
    retry with exponential backoff (~0.5,1,2,4,8s ≈ 15s total) before giving up.
    Any non-404 error is re-raised immediately (genuine auth/SDK failure).
    """
    last_err = None
    for i in range(attempts):
        try:
            return client.files.get_signed_url(file_id=file_id, expiry=expiry)
        except Exception as e:  # noqa: BLE001 — SDK error class path varies by version
            msg = str(e)
            if "404" not in msg and "No file matches" not in msg:
                raise
            last_err = e
            if i < attempts - 1:
                wait = 0.5 * (2 ** i)
                print(f"  signed-url 404 (file not yet queryable), retry {i + 1}/{attempts - 1} in {wait:.1f}s...")
                time.sleep(wait)
    raise last_err


def _run_ocr(client, document, model="mistral-ocr-2512"):
    """Run Mistral OCR on an already-resolved document reference and return the dict.

    `document` is either an inline base64 data-URL or a signed URL — both take the
    same {"type": "document_url", "document_url": ...} shape, so the OCR call and
    its options live here once for both delivery paths.

    `model` defaults to the pinned production model `mistral-ocr-2512` (OCR 3);
    production passes it explicitly via mistral_ocr.py's --ocr-model (from
    services.mistral_ocr.model), and the version-comparison harness overrides it with
    other pinned ids. NEVER default to the `-latest` alias — it silently became OCR 4
    and doubled cost. (OCR 4's structural `blocks` are NOT reachable through this SDK's
    typed `process()` — the harness probes those via a raw /v1/ocr POST instead.)
    """
    ocr_response = client.ocr.process(
        document=document,
        model=model,
        include_image_base64=True,
        extract_header=True,
        extract_footer=True,
    )
    response_dict = json.loads(ocr_response.model_dump_json())
    print(f"Got {len(response_dict['pages'])} pages back")
    return response_dict


def _upload_and_get_signed_url(client, pdf_path, upload_attempts=2):
    """Upload the PDF and return a signed URL, re-uploading on a persistent 404.

    `_get_signed_url_with_retry` already rides out the common eventual-consistency
    lag (~15s of backoff on the same file id). But if that id is genuinely stuck —
    never becomes queryable within the window — re-polling it forever is useless.
    A *fresh* upload gets a fresh id that usually propagates cleanly (this is exactly
    the manual "just re-run the import" fix, automated). So on a persistent 404 we
    upload again from scratch. Any non-404 error (auth/SDK) re-raises immediately.
    """
    last_err = None
    for attempt in range(upload_attempts):
        uploaded_file = client.files.upload(
            file={"file_name": pdf_path.name, "content": pdf_path.read_bytes()},
            purpose="ocr",
        )
        print(f"Upload response: id={uploaded_file.id}")
        try:
            return _get_signed_url_with_retry(client, uploaded_file.id, expiry=1)
        except Exception as e:  # noqa: BLE001 — SDK error class path varies by version
            last_err = e
            msg = str(e)
            is_transient_404 = "404" in msg or "No file matches" in msg
            if not is_transient_404 or attempt == upload_attempts - 1:
                raise
            print(f"  file still not queryable after retries — re-uploading (attempt {attempt + 2}/{upload_attempts})...")
    raise last_err


def _iter_image_xobjects(node, seen, out, depth=0):
    """Collect every image XObject reachable from `node`, recursing through Form XObjects.

    The offenders are NOT page-level images: in a22004 each giant mask sat two Form
    XObjects deep (page → /Fm8 → /Fm7 → /Im4), which is how a naive page-level scan
    misses them entirely. Dict reads only — nothing is decoded here, so this stays free
    for the overwhelming majority of books that have no oversized image at all.
    """
    if depth > 8:
        return
    node = node.get_object()
    if not hasattr(node, "get"):
        return
    resources = node.get("/Resources")
    if resources is None:
        return
    xobjects = resources.get_object().get("/XObject")
    if xobjects is None:
        return
    for name, ref in xobjects.get_object().items():
        obj = ref.get_object()
        subtype = obj.get("/Subtype")
        if subtype == "/Image":
            if id(obj) in seen:
                continue
            seen.add(id(obj))
            out.append((str(name), obj))
        elif subtype == "/Form":
            _iter_image_xobjects(obj, seen, out, depth + 1)


def find_oversized_images(pages, limit=None):
    """Return [(name, obj, width, height)] for images above `limit` pixels, in page order.

    `limit` resolves at CALL time rather than defaulting to the constant in the signature,
    so a test can lower MAX_IMAGE_PIXELS and exercise the real path with a small fixture
    instead of allocating a 40-megapixel one.
    """
    if limit is None:
        limit = MAX_IMAGE_PIXELS
    seen, found = set(), []
    for page in pages:
        _iter_image_xobjects(page, seen, found)
    oversized = []
    for name, obj in found:
        try:
            width = int(obj.get("/Width", 0) or 0)
            height = int(obj.get("/Height", 0) or 0)
        except (TypeError, ValueError):
            continue
        if width * height > limit:
            oversized.append((name, obj, width, height))
    return oversized


def _pdf_bool(value):
    """Read a PDF boolean truthfully.

    `bool(BooleanObject(False))` is True — pypdf's BooleanObject defines no __bool__, so
    every instance is truthy, and its __eq__ compares equal to both True and False. Only
    `.value` tells the truth. An explicit `/ImageMask false` (legal, and some producers do
    write it) read through plain bool() would send a real greyscale image down the stencil
    path and re-embed it as a 1-bit mask — a solid painted blob where the figure was.
    """
    return bool(getattr(value, "value", value))


def _shrink_image_xobject(obj, width, height):
    """Downsample one oversized image XObject in place. Returns (new_w, new_h) or None.

    Stencil masks (`/ImageMask true`, which is what oversized scans usually are) are
    re-embedded AS masks — 1 bit per component, Flate, no colourspace. Converting one to
    an opaque greyscale image would change its meaning: a mask paints the current fill
    colour where the sample is 0 and leaves everything else untransparent, so an opaque
    replacement paints a white box over whatever sits beneath it. Pillow's mode "1"
    packs rows MSB-first padded to a byte boundary, which is exactly the PDF 1-bit
    layout, and pypdf decodes sample 0 to pixel 0 — so the round-trip is polarity-clean.

    Everything else is re-encoded as greyscale JPEG, which is all OCR needs.
    """
    from PIL import Image

    is_mask = _pdf_bool(obj.get("/ImageMask"))
    previous_limit = Image.MAX_IMAGE_PIXELS
    Image.MAX_IMAGE_PIXELS = None  # our own MAX_DECODE_PIXELS is the real guard
    try:
        pil = obj.decode_as_image()
    except Exception as e:  # noqa: BLE001 — any decoder failure falls back to the blank path
        print(f"    could not decode {width}x{height} image ({type(e).__name__}: {e})")
        return None
    finally:
        Image.MAX_IMAGE_PIXELS = previous_limit

    scale = min(NORMALIZED_IMAGE_MAX_DIM / width, NORMALIZED_IMAGE_MAX_DIM / height)
    new_size = (max(1, int(width * scale)), max(1, int(height * scale)))

    if is_mask:
        # Resize in mode "1" directly (nearest). Converting to "L" for a smooth resize
        # would DOUBLE the peak RSS on images that are already the memory problem.
        small = pil.resize(new_size)
        if small.mode != "1":
            small = small.convert("1", dither=Image.NONE)
        obj[NameObject("/Filter")] = NameObject("/FlateDecode")
        obj._data = zlib.compress(small.tobytes(), 6)
        obj[NameObject("/BitsPerComponent")] = NumberObject(1)
        obj[NameObject("/ImageMask")] = BooleanObject(True)
        for key in ("/DecodeParms", "/ColorSpace"):
            if key in obj:
                del obj[NameObject(key)]
    else:
        small = pil.convert("L").resize(new_size)
        buffer = io.BytesIO()
        small.save(buffer, format="JPEG", quality=75)
        obj[NameObject("/Filter")] = NameObject("/DCTDecode")
        obj._data = buffer.getvalue()
        obj[NameObject("/ColorSpace")] = NameObject("/DeviceGray")
        obj[NameObject("/BitsPerComponent")] = NumberObject(8)
        for key in ("/DecodeParms", "/Decode"):
            if key in obj:
                del obj[NameObject(key)]

    obj[NameObject("/Width")] = NumberObject(new_size[0])
    obj[NameObject("/Height")] = NumberObject(new_size[1])
    return new_size


def _blank_image_xobject(obj):
    """Replace an image XObject with a 1x1 transparent-ish blank, decoding nothing.

    The escape hatch for an image too big to decode safely (or one whose decoder threw).
    The figure is lost; the book converts — which beats the whole import dying on a 400.
    """
    is_mask = _pdf_bool(obj.get("/ImageMask"))
    obj[NameObject("/Filter")] = NameObject("/FlateDecode")
    obj._data = zlib.compress(b"\xff" if is_mask else b"\xff", 6)
    obj[NameObject("/Width")] = NumberObject(1)
    obj[NameObject("/Height")] = NumberObject(1)
    obj[NameObject("/BitsPerComponent")] = NumberObject(1 if is_mask else 8)
    if is_mask:
        obj[NameObject("/ImageMask")] = BooleanObject(True)
        if "/ColorSpace" in obj:
            del obj[NameObject("/ColorSpace")]
    else:
        obj[NameObject("/ColorSpace")] = NameObject("/DeviceGray")
    for key in ("/DecodeParms", "/Decode"):
        if key in obj:
            del obj[NameObject(key)]


def normalize_oversized_images(pdf_path, work_dir):
    """Rewrite `pdf_path` without absurdly oversized images, if it has any.

    Returns (path_to_use_for_ocr, report). When nothing is oversized the ORIGINAL path
    comes back untouched and no file is written — the detection is a dict walk, so books
    without the problem pay nothing and their conversion is bit-for-bit unchanged.

    The original is never modified. It stays the user's source of truth and the input the
    downstream pypdf text-recovery passes re-read (image resolution cannot affect text
    extraction, but keeping the blast radius to the OCR call means those passes see
    exactly the bytes they always saw).
    """
    pdf_path = Path(pdf_path)
    report = {"oversized": [], "downsampled": [], "blanked": []}
    try:
        reader = PdfReader(str(pdf_path))
        oversized = find_oversized_images(reader.pages)
    except Exception as e:  # noqa: BLE001 — a scan failure must never block the OCR attempt
        print(f"Oversized-image scan failed ({type(e).__name__}: {e}); sending the PDF as-is")
        return pdf_path, report

    if not oversized:
        return pdf_path, report

    report["oversized"] = [
        {"name": n, "width": w, "height": h, "megapixels": round(w * h / 1e6, 1)}
        for n, _obj, w, h in oversized
    ]
    biggest = max(w * h for _n, _o, w, h in oversized)
    emit_progress(
        3, "pdf_normalize",
        f"Shrinking {len(oversized)} oversized scan(s) (up to {biggest / 1e6:.0f} megapixels) "
        f"so the OCR engine can read this PDF"
    )
    print(f"Normalizing {len(oversized)} oversized image(s) before OCR:")

    budget = _decode_budget_pixels()
    writer = PdfWriter(clone_from=str(pdf_path))
    for name, obj, width, height in find_oversized_images(writer.pages):
        print(f"  {name} {width}x{height} ({width * height / 1e6:.0f}MP)")
        entry = {"name": name, "width": width, "height": height}
        new_size = None
        if width * height <= budget:
            new_size = _shrink_image_xobject(obj, width, height)
        else:
            print(f"    {width * height / 1e6:.0f}MP exceeds the {budget / 1e6:.0f}MP memory "
                  f"budget — blanking instead")
            entry["reason"] = "decode_budget"
        if new_size:
            entry["new_width"], entry["new_height"] = new_size
            report["downsampled"].append(entry)
        else:
            _blank_image_xobject(obj)
            report["blanked"].append(entry)

    normalized_path = Path(work_dir) / "normalized.pdf"
    writer.write(str(normalized_path))
    size_mb = normalized_path.stat().st_size / 1024 / 1024
    print(f"  wrote {normalized_path.name} ({size_mb:.1f}MB) — "
          f"{len(report['downsampled'])} downsampled, {len(report['blanked'])} blanked")
    return normalized_path, report


def fetch_ocr(pdf_path, api_key, model="mistral-ocr-2512"):
    """Send a PDF to Mistral OCR and return the raw response dict.

    Small PDFs (<= INLINE_MAX_BYTES) are sent inline as a base64 data-URL, skipping
    the upload+signed-url dance entirely — that dance's middle step is the source of
    the "No file matches the given query" 404 (see INLINE_MAX_BYTES). Larger files
    must upload (base64 would exceed the request-size limit); that path re-uploads on
    a persistent 404 via `_upload_and_get_signed_url`.

    `model` passes straight through to `_run_ocr` (default keeps production
    behaviour; the version-comparison harness overrides it with a pinned version).
    """
    client = Mistral(api_key=api_key)

    file_size = pdf_path.stat().st_size
    if file_size <= INLINE_MAX_BYTES:
        print(f"Sending {pdf_path.name} ({file_size / 1024 / 1024:.1f}MB) inline (base64, no upload)...")
        b64 = base64.b64encode(pdf_path.read_bytes()).decode()
        document = {"type": "document_url", "document_url": f"data:application/pdf;base64,{b64}"}
        print("Running OCR... (this may take a few minutes)")
        return _run_ocr(client, document, model=model)

    print(f"Uploading {pdf_path.name} ({file_size / 1024 / 1024:.1f}MB)...")
    signed_url = _upload_and_get_signed_url(client, pdf_path)
    print("Running OCR... (this may take a few minutes)")
    return _run_ocr(client, {"type": "document_url", "document_url": signed_url.url}, model=model)


def split_pdf_into_chunks(pdf_path, target_bytes, work_dir):
    """Split a PDF into chunks each under the Mistral 50MB limit.

    Strategy: estimate pages-per-chunk from average page size (with headroom for PDF
    overhead), write each chunk to disk, and if a chunk still exceeds the hard limit,
    halve it recursively. Returns chunk paths in original page order.
    """
    reader = PdfReader(str(pdf_path))
    total_pages = len(reader.pages)
    file_size = pdf_path.stat().st_size

    chunks_dir = work_dir / "chunks"
    chunks_dir.mkdir(parents=True, exist_ok=True)

    chunk_paths = []
    counter = {"i": 0}

    def flush(pages):
        if not pages:
            return
        writer = PdfWriter()
        for p in pages:
            writer.add_page(p)
        chunk_path = chunks_dir / f"chunk_{counter['i']:03d}.pdf"
        with open(chunk_path, "wb") as f:
            writer.write(f)
        size = chunk_path.stat().st_size
        if size > MISTRAL_MAX_BYTES:
            chunk_path.unlink()
            if len(pages) == 1:
                raise RuntimeError(
                    f"Single PDF page is {size / 1024 / 1024:.1f}MB, exceeding Mistral's 50MB limit. "
                    f"This page cannot be OCR'd."
                )
            mid = len(pages) // 2
            flush(pages[:mid])
            flush(pages[mid:])
        else:
            chunk_paths.append(chunk_path)
            counter["i"] += 1

    avg_page_bytes = file_size / max(total_pages, 1)
    # Leave 15% headroom for PDF trailer/xref overhead per chunk.
    pages_per_chunk = max(1, int((target_bytes * 0.85) / avg_page_bytes))

    for start in range(0, total_pages, pages_per_chunk):
        end = min(start + pages_per_chunk, total_pages)
        flush([reader.pages[i] for i in range(start, end)])

    return chunk_paths


def fetch_ocr_chunked(pdf_path, api_key, work_dir, model="mistral-ocr-2512"):
    """For PDFs over Mistral's 50MB limit: split, OCR each chunk, merge responses.

    Image IDs are namespaced per chunk (e.g. c0-img-0.jpeg) to prevent collisions
    when save_images() writes them to media/. Markdown image refs in each page are
    rewritten to match.

    `model` passes through to each chunk's `fetch_ocr` call (default keeps
    production behaviour; the harness overrides it with a pinned version).
    """
    # Percent band 4–45: the downstream digestion stages start at 48
    # (doc_parse), so OCR must finish below that or the bar jumps backwards.
    file_mb = pdf_path.stat().st_size / 1024 / 1024
    emit_progress(
        4, "pdf_splitting",
        f"Large PDF detected ({file_mb:.0f}MB). Splitting into chunks for OCR — this takes longer than smaller files."
    )

    chunk_paths = split_pdf_into_chunks(pdf_path, CHUNK_TARGET_BYTES, work_dir)
    n = len(chunk_paths)
    emit_progress(6, "pdf_splitting", f"Split into {n} chunks. Starting OCR...")

    merged_pages = []
    chunk_boundary_indices = []  # page index where each chunk (after the first) begins
    for i, chunk_path in enumerate(chunk_paths):
        percent = 8 + int(36 * i / n)
        emit_progress(
            percent, "ocr_chunk",
            f"Running OCR on chunk {i + 1} of {n} (each chunk takes around 30-60 seconds)..."
        )
        chunk_response = fetch_ocr(chunk_path, api_key, model=model)

        if i > 0:
            chunk_boundary_indices.append(len(merged_pages))

        for page in chunk_response.get("pages", []):
            md = page.get("markdown", "")
            for img in page.get("images", []):
                old_id = img.get("id", "")
                if not old_id:
                    continue
                new_id = f"c{i}-{old_id}"
                md = md.replace(old_id, new_id)
                img["id"] = new_id
            page["markdown"] = md
            merged_pages.append(page)

    # Cleanup chunk PDFs (the merged ocr_response.json is now the only artifact we need).
    for p in chunk_paths:
        try:
            p.unlink()
        except OSError:
            pass
    try:
        (work_dir / "chunks").rmdir()
    except OSError:
        pass

    emit_progress(45, "ocr_chunk", f"OCR complete for all {n} chunks. Assembling document...")
    return {
        "pages": merged_pages,
        "_chunk_boundaries": chunk_boundary_indices,
    }


def _collect_page_refs_and_defs(md):
    """Return (sorted unique refs, sorted unique defs) for a single page's markdown.

    Thin wrapper over the ONE shared detector (pdf_shared.collect_page_refs_and_defs, also
    used by classify_footnotes). This used to be a drifting lightweight copy — its junk
    signals (a dotless TOC page read as defs 1-13) primed running_max so a page-bottom doc's
    first real [^1] page looked like an anthology reset and everything after it was offset
    +13 (deloitte2025independent), which then re-classified the doc to unknown.
    """
    refs, defs = collect_page_refs_and_defs(md)
    return sorted(r for r in refs if r >= 1), sorted(defs)


_RAW_SUPERSCRIPT_MARK_RE = re.compile(r'[A-Za-z.,;:)\]’”"]\$?\^\{?\d{1,3}\}?|[A-Za-z.,;:)’”"][¹²³⁴⁵⁶⁷⁸⁹⁰]+')


def renumber_chunk_footnotes(response_dict, chunk_boundary_indices=None):
    """Renumber footnote IDs across chunk boundaries so they stay globally unique.

    When a >50MB PDF is split for OCR, each chunk's Mistral response starts its
    footnote numbering from 1, so the merged response contains duplicate [^N]
    markers. This pass walks pages in order, tracks the running max footnote
    number, and when it sees a reset (lowest ref drops to 1 while running max
    >= 5) it offsets that page and everything after it by the running max.

    `chunk_boundary_indices` (optional): when called from fetch_ocr_chunked,
    we know exactly where chunks begin — passing these page indices makes
    detection deterministic. When None (cache re-runs), fall back to heuristic
    detection based on number resets alone.

    Idempotent via response_dict["_footnote_renumber_version"] marker.
    Mutates page["markdown"] in place. Returns the response_dict.
    """
    if response_dict.get("_footnote_renumber_version"):
        return response_dict

    pages = response_dict.get("pages", [])
    if not pages:
        response_dict["_footnote_renumber_version"] = 1
        return response_dict

    # Collect per-page refs+defs
    per_page = [_collect_page_refs_and_defs(p.get("markdown", "")) for p in pages]

    boundary_hint = set(chunk_boundary_indices or [])
    running_max = 0
    seen_ref = False       # has any in-text REF appeared yet?
    total_offset = 0
    reset_boundaries = []  # list of (page_idx, offset_to_add)

    for i, (refs, defs) in enumerate(per_page):
        # Has the document shown a marker BEFORE this page? The collector does not read every
        # marker shape — adf7b3e2 prints its citations as a bare "^{10}" — so a raw superscript
        # counts too: that paper's real restart at page 13 must stay a restart.
        seen_ref_before = seen_ref
        if refs or _RAW_SUPERSCRIPT_MARK_RE.search(pages[i].get("markdown", "")):
            seen_ref = True
        if not refs and not defs:
            continue
        page_max = max(refs + defs) if (refs or defs) else 0

        # A reset (offset everything after it, to keep numbers globally unique) marks a NEW-PAPER
        # boundary in an anthology — where the in-text REFS restart at 1. A page that only carries
        # DEFINITIONS dropping to 1 is the document/chapter ENDNOTES section: those defs are the
        # targets of earlier in-text refs and MUST keep their original numbers, or every ref→def link
        # breaks. (Book 9045b32e: the single "NOTES" section restarting at 1 was read as a new paper
        # and offset +45/+51, so marker 51 bound to the renumbered note 51 — Chase-Dunn — instead of
        # its real definition.) Known chunk boundaries (from the >50MB OCR split) still reset
        # unconditionally; the heuristic path now requires a genuine REF restart.
        ref_restart = bool(refs) and min(refs) == 1
        # The FIRST markers in a document never restart anything: there is nothing before them to
        # restart from. Numbered lines ahead of them (a contents page's "2. Developing countries
        # initiatives", "3. Open Access…") read as defs up to 5, and the first real markers 1–3
        # then looked like a new paper: every later marker was shifted +5 onto the PRINTED notes
        # 6, 7… (d1cca0af: "Global Knowledge Partnership 1997" opened a numbered list item while
        # its own note sat unshifted in the last page's footer). Deliberately only that: a later
        # restart keeps the old rule, because in a page-bottom book each page's markers are small
        # numbers and a stricter test reclassified architecture-ofcomputer-hardware and cost 13
        # notes.
        is_reset = running_max >= 5 and (i in boundary_hint or (ref_restart and seen_ref_before))
        if is_reset:
            total_offset += running_max
            reset_boundaries.append((i, total_offset))
            running_max = page_max  # reset tracking for this new sub-sequence
        else:
            running_max = max(running_max, page_max)

    # Apply offsets. Iterate boundaries in reverse so later offsets apply first
    # (we walk forward but each boundary's offset replaces the prior one).
    page_offsets = [0] * len(pages)
    if reset_boundaries:
        # Build per-page offset lookup
        active_offset = 0
        boundary_map = {idx: off for idx, off in reset_boundaries}
        for i in range(len(pages)):
            if i in boundary_map:
                active_offset = boundary_map[i]
            page_offsets[i] = active_offset

        for i, page in enumerate(pages):
            off = page_offsets[i]
            if off <= 0:
                continue
            md = page.get("markdown", "")

            # Normalize superscripts and LaTeX-superscripts to [^N] before
            # shifting, otherwise non-[^N] forms slip through unchanged and
            # collide with the un-shifted IDs from earlier pages.
            md = convert_footnotes(md)
            md = expand_latex_superscripts(md)

            # Renumber [^N] (refs and defs alike)
            def _shift_footnote_ref(m, _off=off):
                return f'[^{int(m.group(1)) + _off}]'
            md = re.sub(r'\[\^(\d+)\]', _shift_footnote_ref, md)

            # Renumber bracket-form [N] line-starts only when small N (defs),
            # so we don't corrupt things like [2015]
            def _shift_bracket_def(m, _off=off):
                num = int(m.group(1))
                if num < 1 or num > 500:
                    return m.group(0)
                return f'[{num + _off}]{m.group(2)}'
            md = re.sub(r'^\[(\d+)\]( .)', _shift_bracket_def, md, flags=re.MULTILINE)

            # Renumber "N. text" line-starts (numbered def lists on notes pages).
            # Only shift when the original N is small (def-sized) to avoid
            # renumbering legitimate numbered lists in body prose.
            def _shift_numdot_def(m, _off=off):
                num = int(m.group(1))
                if num < 1 or num > 200:
                    return m.group(0)
                return f'{num + _off}. {m.group(2)}'
            md = re.sub(r'^(\d{1,3})\. (\S)', _shift_numdot_def, md, flags=re.MULTILINE)

            page["markdown"] = md

    response_dict["_footnote_renumber_version"] = 1
    response_dict["_footnote_renumber_boundaries"] = [b[0] for b in reset_boundaries]
    response_dict["_footnote_renumber_page_offsets"] = page_offsets
    return response_dict


def revert_partial_renumber(response_dict):
    """UNDO the segment renumbering for a page_bottom book — it is HALF-APPLIED and half is
    worse than none. renumber_chunk_footnotes shifts [^N] forms and LINE-START [N] / 'N.'
    definition lines by each segment's offset but never inline bracket [N] refs or plain
    'N Text' def lines — so a page can carry refs [15] with defs [284] (3f202e8f p200), or
    shifted refs against unshifted mid-page defs (p67). Mismatched pairs never license as
    page-bottom footnotes AND a ref collides with another chapter's same-numbered note: a
    confidently WRONG link, the worst failure mode. Completing the shift is a losing game —
    every marker-form family Mistral uses would need its own shifted/unshifted bookkeeping.

    Reverting is exact: the RAW Mistral pages were internally consistent, ALL inconsistency
    came from the shift, and the per-page offsets it applied are recorded in
    _footnote_renumber_page_offsets. Subtract each page's offset from exactly the three
    patterns the pass shifted, restoring the original print numbering everywhere. Chapter
    restarts then don't matter: page_bottom assembly's renumber_page_footnotes owns global
    uniqueness and renumbers each page's ref+def pairs TOGETHER.

    Caller MUST gate to classification == 'page_bottom' — other layouts (chapter/document
    endnotes) rely on the shifted numbering staying consistent with their own offset logic.
    Idempotent via _footnote_renumber_reverted. Returns the number of pages touched."""
    if response_dict.get("_footnote_renumber_reverted"):
        return 0
    offsets = response_dict.get("_footnote_renumber_page_offsets") or []
    touched = 0
    for i, page in enumerate(response_dict.get("pages", [])):
        off = offsets[i] if i < len(offsets) else 0
        if off <= 0:
            continue
        md = page.get("markdown", "")

        def _unshift_caret(m, _off=off):
            num = int(m.group(1))
            return f'[^{num - _off}]' if num - _off >= 1 else m.group(0)

        def _unshift_bracket_def(m, _off=off):
            num = int(m.group(1))
            return f'[{num - _off}]{m.group(2)}' if num - _off >= 1 else m.group(0)

        def _unshift_numdot_def(m, _off=off):
            num = int(m.group(1))
            return f'{num - _off}. {m.group(2)}' if 1 <= num - _off <= 200 else m.group(0)

        new_md = re.sub(r'\[\^(\d+)\]', _unshift_caret, md)
        new_md = re.sub(r'^\[(\d+)\]( .)', _unshift_bracket_def, new_md, flags=re.MULTILINE)
        new_md = re.sub(r'^(\d{1,3})\. (\S)', _unshift_numdot_def, new_md, flags=re.MULTILINE)
        if new_md != md:
            page["markdown"] = new_md
            touched += 1
    response_dict["_footnote_renumber_reverted"] = True
    return touched


def restore_persisted_renumber(response_dict):
    """Undo a renumber an OLD converter wrote INTO the cached ocr_response.json, so the cache is
    Mistral's own output again before anything reads it. Returns the number of pages restored.

    Until the "never written back" invariant, renumber_chunk_footnotes saved its shifted
    markdown over the cache and stamped `_footnote_renumber_version`, which makes every later
    renumber a no-op — so those books have been converted from shifted numbers ever since. The
    `footer` field was never shifted, and folding it only pairs on the printed numbers: a law
    review whose notes sit in the footer printed 27–33 under markers rewritten to [^48]–[^55],
    and 47 of its 58 notes never reached the book (information-wants-to-be-free); an anthology
    lost 260 of 342 (world2000world). revert_partial_renumber subtracts exactly the per-page
    offsets the cache recorded; dropping the stale markers then lets this run classify, fold
    and renumber (in memory) exactly as it does for a cache that was never touched.
    revert_partial_renumber's own page_bottom gate predates this: it was written for caches
    that carried the shift, which no layout should now be handed."""
    if not response_dict.get("_footnote_renumber_version"):
        return 0
    if not any(o > 0 for o in (response_dict.get("_footnote_renumber_page_offsets") or [])):
        return 0
    if response_dict.get("_footnote_renumber_reverted"):
        return 0
    touched = revert_partial_renumber(response_dict)
    for key in ("_footnote_renumber_version", "_footnote_renumber_boundaries",
                "_footnote_renumber_page_offsets", "_footnote_renumber_reverted"):
        response_dict.pop(key, None)
    return touched


def detect_segment_boundaries(response_dict, footnote_meta):
    """Identify multi-paper boundaries from footnote-number resets, anchored to headings.

    Only renumber-detected resets are treated as candidates for being paper
    boundaries — most documents that legitimately have many `# ` headings
    (multi-chapter books) DO NOT restart footnote numbering between chapters,
    so the reset signal is what distinguishes an anthology from a single work.

    For each renumber boundary we anchor to the nearest top-level `# ` heading
    (on the boundary page itself or the one before — paper titles often sit
    on a page just before the first footnote ref of the new paper). Resets
    that don't correlate with any nearby `# ` heading are dropped, on the
    assumption that they're chunking artifacts rather than real paper breaks.

    Returns a sorted, deduplicated list of page indices. Empty for documents
    with no inter-paper resets.
    """
    if not footnote_meta:
        return []
    pages = response_dict.get("pages", [])
    if not pages:
        return []

    raw_boundaries = sorted(set(response_dict.get("_footnote_renumber_boundaries") or []))
    if not raw_boundaries:
        return []

    confirmed = set()
    for page_idx in raw_boundaries:
        if page_idx <= 0 or page_idx >= len(pages):
            continue
        md = pages[page_idx].get("markdown", "") or ""
        prev_md = pages[page_idx - 1].get("markdown", "") or ""
        if re.search(r'^# [^#]', md, re.MULTILINE):
            confirmed.add(page_idx)
        elif re.search(r'^# [^#]', prev_md, re.MULTILINE):
            confirmed.add(page_idx - 1)
        # No nearby heading → almost certainly a chunking artifact; skip.

    # Dedupe near-adjacent boundaries (within 2 pages = same paper break)
    if not confirmed:
        return []
    sorted_b = sorted(confirmed)
    merged = [sorted_b[0]]
    for b in sorted_b[1:]:
        if b - merged[-1] <= 2:
            continue
        merged.append(b)
    return merged
