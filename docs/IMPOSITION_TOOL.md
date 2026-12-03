# PPS Auto-Imposition Tool — how it works & how to run it

Browser-based, vector-preserving sheetwise imposition. Takes the artwork a
customer's order put on Google Drive and lays it out step-and-repeat on the
correct press sheet — the **same count, sheet, and orientation the calculator
priced** — then files the imposed, press-ready PDF back **into the same order
folder** on Drive.

Design spec / failure-mode analysis: `docs/IMPOSITION_TOOL_BRIEF.md`.

## Files

| File | Role |
|---|---|
| `imposition-tool.html` | The whole tool: layout engine + PDF engine (pdf-lib) + UI. Runs in the browser — nothing to install, no server-side PDF processing. |
| `pps-imposition.php` | wp-admin host: **PPS Calculators → Imposition** page (iframe) + AJAX bridge to WooCommerce and the existing Drive OAuth (`pps-gdrive.php`). Loaded by `pps-calculators.php`. |

## Two ways to use it

### 1. In wp-admin (the normal way)

**PPS Calculators → Imposition.** The page lists recent orders that have a
Drive artwork folder, with the spec already parsed from each line item's
`_pps_metadata` (calc type, trim size, sides, qty). Click **Impose** on a row:

1. The artwork is pulled from the order's Drive folder through the site's
   existing Drive connection. Matching is **per line item** (via the item's
   `_pps_artwork_files` deliverable names / `_pps_gdrive_file_id`), preferring
   its `*_print-ready.pdf` — a multi-item order can never impose the wrong
   item's art. Folder listings are cached ~3 min (Refresh busts the cache).
2. The engine imposes it and shows a rendered preview of every sheet side.
3. Review, then **Send to order's Drive folder** — the file lands next to the
   artwork as `IMPOSED_Order-<id>-i<item>_<job>_<trim>_<imp>up_<sheet>.pdf`,
   and an order note is added. The IMPOSED badge is per item (the `-i<item>`
   tag), and a failed Drive listing shows DRIVE ERROR instead of a
   misleading "no art".

**⚡ Impose all pending** runs the whole queue in one click: for every row
with a spec, artwork, and no IMPOSED file yet, it downloads, imposes, and
files the result back to Drive, then reports any failures.

No new Google login — it reuses the refresh token stored by `pps-gdrive.php`.

#### Approval binding (is this the file the customer approved?)

Orders placed since the proof-parity work carry `_pps_proof_hash` on the line
item — the SHA-256 the calculator computed over the print-ready bytes at the
moment of approval (written by `pps-proof-status.php`). The queue passes it
through as `proof_hash`, and the tool hashes what Drive actually returned and
compares:

| State | Meaning | What happens |
|---|---|---|
| `unbound` | order predates hashing | nothing; imposes as normal |
| `verified` | byte-for-byte the approved file | ✓ noted on load |
| `mismatch` | **not** the approved file | red banner, and the output filename gains `_UNAPPROVED` |
| `unverifiable` | hash present, `crypto.subtle` absent (wp-admin not on HTTPS) | warned, imposes unflagged |

**A mismatch advises, it never refuses.** Prepress must be able to impose a
file the customer never approved — a corrected re-export, a fixed bleed, a
font substitution caught after approval. But it can't do it quietly: the flag
rides on the *filename*, so it survives into the Drive folder and the press
room rather than living on one screen. A manual drag-and-drop while a
hash-bound order is loaded goes through the same check (otherwise dropping a
file in was a silent bypass), and **Impose all pending** lists every
mismatched row in its summary as well as flagging the file.

#### Order status and Hide

Each row carries an order-status dropdown and a **Hide** button. Status
changes are **silent** (`set_status()` + `save()`): the status is written and
an order note records who changed it, but the WooCommerce transition does not
run, so **no customer email is sent** — a prepress queue moving a job along
must not mail the customer as a side effect. The trade-off is that nothing
else hooked on `woocommerce_order_status_*` runs either (stock reduction,
analytics, fulfilment integrations); use the order screen when the transition
— or the email — is what you actually want.

### 2. Standalone (GitHub Pages / any browser)

Open `imposition-tool.html` directly (after merge:
`https://pdevvle.github.io/priorityprintservice.com/imposition-tool.html`).
No WordPress context → no order queue; drag any PDF in (drop the
`*_manipulation_manifest.txt` too and the spec autofills), set the spec, and
download the imposed PDF. Useful for testing and one-off jobs.

## What the engine guarantees (the four historical failure modes)

- **(a) Bad PDF output** — source pages are embedded as **vector XObjects**
  (pdf-lib `embedPdf`), never rasterized; fonts/CMYK pass through untouched.
  Every output sheet gets explicit MediaBox/CropBox/BleedBox/TrimBox, and a
  preflight reloads and validates the file before it can be downloaded or
  uploaded.
- **(b) Wrong orientation** — the source page's `/Rotate` is read and
  compensated; a cell is rotated 90° **only** when the art's own displayed
  orientation differs from the cell's. Duplex backs use mirrored cell
  positions per the press flip edge (default **short edge** — Fiery
  short-edge feed on 13″ sheets; long-edge selectable) and the back's 180°
  tumble is **derived automatically** (needed exactly when the flip axis is
  perpendicular to the placed art's head axis — flats and booklets share the
  rule). Auto is the default; force-0/force-180 remain as overrides. All
  four flip×rotation combinations are asserted by the physical duplex
  simulator in `tests/imposition/duplex_sim.py`.
- **(c) Wrong cropping** — art is located by **TrimBox** (fallback:
  BleedBox − 0.125″, then MediaBox size heuristics: bleed-inclusive /
  exact-trim / fit-to-trim). Scaling is always **fit-to-trim (contain)** —
  content is letterboxed, never crop-filled. Every cell is hard-clipped to
  its allowed bleed box so neighbours can't overlap.
- **(d) Arbitrary fill** — deterministic step-and-repeat: same source page,
  identical transform, in every computed cell. No cell is ever undefined.
  (Gang runs of multiple jobs are out of scope for v1.)

## Layout rules (mirror of calculator pricing)

- `flatGrid`/`flatImp`/`stickerImp` in `imposition-tool.html` are verbatim
  ports of the calculators' `calcBrochureImp`/`calcPostcardImp`/
  `calcLetterheadImp`/`calcGreetingImp`/`calcStickerImp`. A 31k-case sweep
  against the live calculator files verified 0 mismatches at build time.
  **If a calculator's imp function changes, change the tool's copy too.**
- Flats: 13×19 (usable 18.5×12.5); imp<1 → 13×27.5 (usable 27×12.5), same
  two-sheet rule as the calculators. Stickers: 12×18 crack-n-peel, fixed
  0.25″ pitch. Bleed 0.125″ everywhere.
- Gutter policy (flats/stickers): 0.25″ (full double bleed) preferred,
  squeezed to 0.125″ then butt-cut 0″ only when the priced count can't fit
  otherwise — reported in the UI and slug. A **gutter override** (0–0.5″)
  replaces the auto policy; if the priced count can't fit at that gutter
  the tool refuses (same mismatch flow as always).
- **Saddle spreads BUTT by default**: signatures share ONE cut line and
  the interior bleed is cropped at it (each spread's clip stops at the
  shared trim), so bleed never manufactures a gutter the operator didn't
  ask for. The Gutter select (shown as "Butt (default)" for saddle) still
  spaces spreads out explicitly when wanted. Verified: every spread
  renders pixel-identical inside trim whether butted or guttered, on all
  faces, with no neighbour-bleed leak across the shared cut.
- **Layout position**: by default the trim block is **jogged 0.5″ against
  the sheet's lower-right corner** on the front — the back mirrors across
  the short-edge flip to the lower-LEFT, i.e. the same physical corner, so
  the cutter jogs both sides against one registration corner. Centered and
  custom (from-right / from-bottom) overrides available. The block is always
  clamped so the trim stays inside the printable area; if bleed would fall
  outside it, the tool warns.
- **Efficient mode** (flats imaging ≥2-up on 13×19, **and saddle booklets**):
  lays the same piece out on **13×27.5**, the multiple expanding to fill the
  27″ usable axis (e.g. 11×8.5 goes from 2-up to 3-up per pass). Pricing basis
  stays the 13×19 imp — badge and slug show both numbers. For **saddle
  stitch**, the "piece" is a printer's spread: efficient mode step-and-repeats
  more identical **signature copies per sheet** on the oversize sheet (e.g. a
  5.5×8.5 booklet goes 2→3 copies/side), cutting press passes for the same
  book count. It only fires when 13×27.5 actually holds more copies than the
  priced 13×19 layout (otherwise it says so and stays on 13×19); duplex
  registration on the wide sheet is verified by the physical simulator on
  both flip edges.
- **Optional content (PDF layers) is preserved.** `pdf-lib` copies a page's
  marked content and its OCG objects but NOT the catalog's `/OCProperties` —
  the dictionary recording which layers are switched OFF. Without it every
  layer defaults to visible, so a customer's HIDDEN layer prints. This bit a
  real job (Nursing Form, 2026-08-25): a hidden Illustrator "Layer 1" ghosted
  behind the live artwork on all four cells — 31% of the ink on the sheet.
  The tool now rebuilds `/OCProperties` on the output, carrying the source's
  ON/OFF state onto the copied OCGs, and additionally stamps hidden groups
  `/Usage /Print /PrintState /OFF` so a RIP reading usage rather than the
  default config also leaves them out. A warning names how many hidden layers
  were found. Applies to imposition (flats, saddle, gang) and the CLEAN 1:1
  copy alike. The visibility is *carried*, not flattened: marked-content
  nesting and `q`/`Q` nesting are independently legal in PDF (that very file
  opens a `q` inside the hidden block and closes it after the `EMC`), so
  cutting the block out by hand corrupts the graphics state. If a RIP ignores
  optional content entirely, flatten the layers in the source.
  - The mapping is a **parallel walk of source and copy by resource name**,
    matching by ref identity — never by layer NAME, which is per-namespace and
    routinely duplicated (the motivating file has four OCGs called "Layer 1",
    two on, two off). Covered shapes: BDC marked content via `/Properties`,
    `/OC` sitting directly on image/form XObjects, **OCMD membership dicts**
    (AnyOn default — hidden iff every member is off), nested XObjects with
    their own `/Properties` namespaces, and pages whose `/Resources` are
    INHERITED from the Pages tree. `/VE` visibility expressions are not
    evaluated (treated as visible — the safe direction). An entry with no
    source counterpart stays visible.
  - Implementation note: `asDict()` exists because a pdf-lib `PDFDict` *also*
    has a `.dict` property — the internal `Map`, not a sub-dictionary — so the
    `.lookup` test must come first or form XObjects silently read as empty.
    Collection happens after `await out.flush()`, because `embedPdf` is lazy
    and the copied XObjects do not exist in the context until then.
- **Parent sheet override** (`spec.sheet`): `auto` (the product's own press
  sheet) / `13x19` / `13x27.5` / `12x18` / `custom` with `sheetLong`,
  — a custom sheet's key carries its dimensions (`custom17x11`) so the slug
  and `IMPOSED_` filename stay traceable, and an imp:1 booklet on a forced
  parent sheet passes preflight (the spread-count expectation is pinned, the
  sheet identity is the operator's call) —
  `sheetShort` and `sheetMargin` (imageable margin per edge, default 0.25″ —
  what all three stock sheets use). Long/short are normalised, so entering them
  either way round works. Capped at 60″; a margin that leaves no printable area
  is refused. It changes only the **physical** sheet — the priced imp stays what
  the calculator quoted, so a count that no longer fits raises the usual
  refusal (with `allowBestFit` as the escape hatch) rather than silently
  changing. Marks, slug and the full-sheet-fill bound all follow the new
  imageable area, and the output page is the custom size. Efficient mode and
  the manual grid use the forced sheet when one is set; a sticker job on a
  non-12×18 parent is laid out by the generic grid search and warned about,
  since the crack-n-peel pitch no longer applies.
- **Marks are three independent switches**: `spec.marks` (crop/trim marks),
  `spec.foldMarks` (saddle fold guides) and `spec.slug` (the slug line). Each
  can be hidden on its own — e.g. marks off but slug kept, for pre-cut stock or
  a customer-facing proof. `marks` stays the master for older specs: an explicit
  `marks:false` with nothing else still silences all three, exactly as before.
- **Pull art off trim** (`spec.artInset`, inches): for the recurring case of
  customer art whose text crowds the cut. Shrinks the placed art about the cell
  centre so every edge backs away from the trim, then the add-bleed synthesizer
  fills the ring it opens — from the art's new edge out past the cut to the
  bleed box. The two settings are one operation: the inset makes the room, the
  bleed fill makes up the difference (the fill band becomes `inset + bleed`).
  - Scale is **uniform** — customer art is never distorted — so one factor
    cannot give the same inset on both axes. It solves for the SHORT axis, so
    the value is a guaranteed **minimum** on every edge and the long axis pulls
    in proportionally further (a 0.125″ inset on 4×2 gives 0.125″ down,
    0.250″ across). The UI shows the resulting factor and both distances.
  - Works with art that already has bleed: pulling the art in drags its bleed
    in too, so the ring is filled from wherever the art's outer edge lands.
    Internally `art.covX/covY` is the signed coverage past the trim after every
    scale factor (fit-to-trim, shy-art pre-scale, inset); the fill reflects
    about that edge with band `bleed − cov`, which reduces **exactly** to the
    previous trim-edge mirror when there is no inset (byte-verified).
  - **Text-safe detection widens with it** — the reflected band is bigger, so
    `auto` searches for text within `bleed + inset` of the trim rather than
    just the bleed.
  - Refuses rather than print something unusable: combined with **Scale art up
    to bleed** (the two are opposite operations — scale re-expands to the bleed
    box and undoes the inset); with **Add bleed off** when the art cannot cover
    the gap (that band would print paper-white *inside* the trim); or when the
    inset would shrink the art by more than half.
  - Recorded on the slug as `PULLED OFF TRIM <n>in`.
- **Creep / shingling compensation** (saddle, `spec.creep`): folded signatures
  nest, so inner leaves push outward and trim narrower than the cover. The
  operator sets the TOTAL shift at the innermost signature; the cover gets none
  and the rest ramp linearly (`creep · k/(S−1)`) — the same way Fiery states it.
  Content slides spine-ward (left page +, right page −); the **trim and clip
  rects deliberately do not move**, because the guillotine still cuts in the
  same place. The sliver that opens at the outer edge is covered by the art's
  bleed, so a no-bleed file wants Add bleed on too. Capped at 0.5″ with a
  message that the value is a total, not per-signature. Verified: ramp linear
  to ±0.005″ across 8 signatures (ink-profile correlation), the two halves shift
  in OPPOSITE directions, trim/clip byte-identical with creep on, and duplex
  registers on both flip edges.

  **The creep confirmation used to lie (fixed 1.22).** The warning block sat
  *above* `const creep = creepOf(spec)` in `imposeSaddle`. Babel Standalone
  rewrites `const` to `var`, so instead of the TDZ ReferenceError a modern
  build would throw, the read silently returned `undefined` — and every job
  reported *"N nested sheets and no creep compensation set"*, including jobs
  whose content was being shifted correctly. The geometry was always right;
  only the message was wrong, which is the worse failure for a shop: an
  operator told creep is unset will set it again. Moved below the declaration.
  **Keep every use of `creep` below its declaration** — and treat the same
  pattern as a live hazard anywhere else in this file, because the in-browser
  Babel build converts what should be a hard error into a silent `undefined`.
  If these calculators ever compile ahead of time (`tools-compile-calcs.mjs`),
  a latent instance of this becomes a page-breaking ReferenceError instead.
- **Free art scale** (`spec.artScale`, 25–400%): a plain scale on the placed
  art, up or down. Independent of the bleed-coupled pull-off-trim inset — the
  two compose — and it feeds the same `covX/covY` coverage maths, so scaling
  down inherits the refusal that stops a band printing paper white inside the
  trim. Scaling up simply clips to the cell. Verified exact at 90% and 110%
  against interior markers.
- **Manual signature copies** (saddle): the same control on the saddle side —
  the operator sets copies across × down outright instead of taking the spread
  count from the priced imp table, so a booklet can be ganged 3-up on the
  oversize sheet for fewer press passes. Every copy on a side is the SAME
  signature (verified byte-identical cell-to-cell), pagination and the duplex
  flip are unaffected, and the count is flagged against the priced imp exactly
  like a flat's manual grid — badge, warning, slug, excluded from the parity
  preflight. Refuses with a footprint report when the copies cannot fit.
- **Blank pages no longer abort the job** (1.28). A page with no `/Contents`
  is a perfectly legal blank — an inside front cover left empty, a deliberate
  blank in a book block. pdf-lib will happily *embed* such a page and then
  throw **"Can't embed page with missing Contents"** later, when the lazy embed
  is materialised at flush. So the failure surfaced far from its cause, and the
  tool refused a whole job over a file that opened fine everywhere else
  (`cover_and_interior_PRINT`, 2026-09-04: 52pp booklet, pages 2 and 51 blank).
  `ensurePageContents()` now gives every content-less page an empty stream at
  load, on every path that loads a source document — front, back, gang members
  and the CLEAN copy. Verified: the file images 52pp → 13 signatures → 26 sheet
  sides, and the sheet carrying the two blanks measures **0.11% ink** (marks and
  slug only) instead of failing. 26 regression cases byte-identical.
- **Guts only / cover only** (1.28) — `spec.pbPart` (`both` | `guts` | `cover`).
  A book-block reprint is a common job and needs neither a cover file nor a
  spine, so **guts-only does not ask for one** and takes the dropped file as the
  block as-is rather than guessing which pages are covers. The multi-page
  control chooses how the block gangs up (gang in order, cut & stack, repeat).
  Cover-only skips the block entirely.
- **Perfect bound** (1.27) — images as **two press jobs**, because it is two:
  a flat **cover** (back | spine | front) on cover stock and the **guts** book
  block on text stock. The tool emits two files, each with its own layout,
  filename, preview and Drive upload.

  - **Cover**: piece = `2 × pageWidth + spine` × `pageHeight`, 2-sided
    (outside / inside), step-and-repeat on the sheet.
  - **Guts**: interior pages at trim size, **ganged in order** — each cell is a
    leaf, so a 4-up duplex sheet carries block pages 1,3,5,7 on the front and
    2,4,6,8 on the back.

  **Two input shapes, both supported**, because both are in use:
  a single reading-order PDF (saddle-style) from which the cover is BUILT —
  outside from pages *last* and *1*, inside from pages *2* and *second-to-last*,
  guts from everything between — or the calculator's own template pair, where
  the cover file already carries the spine allowance and is used as-is. A
  supplied cover whose width does not match `2 × trim + spine` (±¼″, with or
  without bleed) is refused with both numbers.

  **Spine width is operator-entered and required.** `calcSpineInches()` in
  `calc-perfect-bound.html` (text leaves × caliper + 2 × cover caliper + 0.005″
  glue) is what the customer was quoted from — an estimate at nominal caliper.
  The press room measures the glued block; a wrong spine ruins every cover
  printed, so the tool will not guess one. Values over 3″ are refused as a
  likely mm/inch mix-up.

  **Neither half has a priced imposition** — the calculator prices the book, not
  a sheet layout — so both place the best physical fit, are marked `unpriced`,
  say so in the warnings, and are excluded from the parity preflight.

  Verified on a stamped 40-page fixture: cover cell exactly `8.500 × 11.250″`
  with the spine gap measuring **exactly 0.250″**; every cover cell carries
  back+front outside and inside-front+inside-back on the reverse; **18/18 guts
  cells back the next page** on a short-edge flip. 33 regression cases across
  four suites byte-identical.

  ### Layout controls, per half (1.30)

  Perfect bound gets the same manual controls saddle and flats have — manual
  **columns × rows**, **per-gap gutters**, **fill full sheet** and a **press
  sheet** pick — but **one set per half**. That is not a convenience: the cover
  and the book block are different pieces on different stock, so a column count
  that suits one is meaningless for the other, and a gap array sized for a 2×1
  cover is simply the wrong length for a 4×2 guts grid.

  ```js
  spec.pbGrid = {
    cover: { gridAcross: 2, gridDown: 1, colGaps: [0.75] },
    guts:  { gridAcross: 3, gridDown: 2, gridSheet: "13x27.5" },
  }
  ```

  Only `gridAcross`, `gridDown`, `gridSheet`, `colGaps`, `rowGaps`,
  `fillSheet` and `gutter` are read (`pbPartOverrides()`); the whitelist exists
  so a per-half override can never reach trim size, spine or artwork handling.
  Anything absent stays automatic, so a half the operator never touched behaves
  exactly as it did before these controls existed.

  **The top-level grid and gutter settings no longer reach either half.** They
  used to reach *both*, which could not work: one gap array against two
  different grids meant at least one half fell back to the uniform gutter and
  emitted *"custom gutters were set for a different grid"*. They are cleared
  now, and each half takes only its own.

  In the UI it is one panel with a **Cover / Guts** selector, each tab showing
  that half's live grid and block-vs-sheet figures. Both layouts are computed
  from the spec alone, so the feedback is there **before any file is dropped**,
  and a half that refuses (an over-large grid) shows its error beside the
  control that caused it rather than blanking the panel.

  The manual-grid warning also stopped claiming *"pricing assumed 0-up"* on a
  perfect-bound job — there is no priced imp to compare against, so it now says
  the operator's grid is the only layout there is. Setting this up exposed the
  flats' `gridSheet` press-sheet select as well, which had state and no control.

  ### Orientation: the saddle trap, inherited and fixed (1.30)

  Perfect bound binds on the **height** edge, so its two size boxes are
  *width × height* exactly as saddle's are — and 5.5×8.5 is a different product
  from 8.5×5.5. But the drop-time autodetect and the trim re-apply both tested
  `isSaddle` only. Dropping a portrait book therefore normalised it to
  long × short, and the tool built a **17.25″-wide cover** out of a 5.5×8.5 book
  with every guts page turned 90° — silently, because the trim-conflict check
  compares long/short and a swap has the identical pair.

  This is the same bug saddle had in v1.21; perfect bound simply never received
  the fix when it arrived in 1.27. Now: both paths test `isSaddle || isPB`, the
  drop-time flip warning covers perfect bound with its own wording, and
  `imposePerfectBound` **refuses** artwork whose page orientation contradicts
  the spec — which also covers the wp-admin order path, where the spec is
  authoritative and no autodetect ever runs.

  ### Product predicates name properties, not products (1.31)

  Asked whether the 1.30 bug could recur, the honest answer was to audit every
  `calc === "saddle"` / `isSaddle` site in the tool. It already had — three
  more times, from the identical root:

  1. **The order queue.** `specFromRow` recovered width × height from
     `sizeLabel` for `row.calc === "saddle"` only. Every perfect-bound order
     loaded from the queue arrived long × short — landscape — and built a
     `2 × 8.5 + spine` cover out of a 5.5×8.5 book. Silent in 1.27–1.29;
     refused by the 1.30 engine guard (so the operator had to swap the boxes
     by hand on every PB order); right only now.
  2. **The manifest.** `parseManifest` mapped any "Booklet Specifications"
     manifest to `saddle`, because saddle was the only booklet when it was
     written. Dropping a perfect-bound job's manifest switched the product to
     Saddle stitch.
  3. **The flats' multi-page mode reached the guts.** The "Multi-page file"
     select is gated `!isSaddle`, so it rendered for perfect bound, and its
     state — default `repeat` — went into the spec, where the guts read
     `spec.multiMode || "gang"`. **From wp-admin, every perfect-bound book
     block imposed pages 1+2 only, on every cell**, with the warning buried
     among the notes. The engine harness never saw it because its specs omit
     the key and hit the `"gang"` fallback; only driving the real UI showed
     10 sheet sides where there had been 2.

  All four bugs (counting 1.30) share one cause: `isSaddle` was standing in
  for two *properties* that saddle was merely the only product with —

  - **bound** — binds on the height edge, so the size boxes are width × height
    and orientation is part of the spec;
  - **book** — the artwork is one reading-order document, not N pieces, so no
    multi-page mode, no "switched to 2-sided" heuristic, always duplex,
    quantity means books.

  The fix is structural rather than another `|| isPB`:

  ```js
  const BOOK_CALCS  = ["saddle", "perfect-bound", "coupon"];
  const isBoundCalc = calc => BOOK_CALCS.includes(calc);
  const isBookCalc  = calc => BOOK_CALCS.includes(calc);
  ```

  Two names over one list on purpose — a site says *which property* it depends
  on, and the day the two sets diverge the split is already drawn. Every site
  that was testing the product name for one of these reasons now tests the
  property; the genuinely saddle-only branches (signature pagination, step and
  repeat, creep, fold guides) still test `isSaddle`, which is what it should
  mean. **A new bound product goes into `BOOK_CALCS` and nowhere else.**

  Riders: the guts are hard-wired to `gang` (there is no PB control for it, so
  nothing may leak in); the spec never carries `multiMode` or a `sides` other
  than 2 for a book; manifests now read a `Binding:` line — the perfect-bound
  and coupon calculators write one from this commit, and an older manifest
  with none keeps the page size as width × height and asks for the binding
  rather than guessing saddle. `specFromRow`, `BOOK_CALCS` and both predicates
  are on `window.__ppsImpose` so a headless test can pin them.

  A testing gotcha this turned up: the regression normaliser strips pdf-lib's
  Info dates but **cannot see the slug's date**, which sits inside a
  Flate-compressed content stream. A baseline generated on a different
  calendar day is therefore a guaranteed false positive at identical byte
  size. Regenerate the baseline same-day, from the previous build, before
  comparing.

  ### Print-safety audit — browser PDF → Fiery → Ricoh 7200x (1.34)

  The question asked was: what in this browser-side pipeline would print wrong
  or fail on the press? Suspicions were turned into fixtures that provoke
  them, and the engine was measured against each. Findings, in order of harm:

  | # | Fault | Measured before | Fix |
  |---|---|---|---|
  | 1 | **Encrypted source imposed as garbage, silently.** pdf-lib parses an owner-password file (`ignoreEncryption`) but never decrypts; the streams are copied still-encrypted. | 0 ink on every cell, nine "syntax error in content stream" faults, no warning — Fiery prints blank or errors | `loadPdf()` on every source path (drop, queue, back file, gang, cover, slipsheet design, CLEAN) refuses by file name with the Acrobat steps to remove security |
  | 2 | **MediaBox origin ≠ (0,0).** pdf-lib's form BBox is `[0 0 w h]`, so an Acrobat-cropped page (`[-9 -9 621 801]`) is offset by its origin and clipped at the BBox. | red square −0.257″ / −2.38″ from where the cell said; right bleed lost | `pageBox()` + `embedPageBox()`: the exact box, with its origin, is handed to `embedPage`; all measurement uses the same box |
  | 3 | **CropBox ignored.** A page carrying slug/registration area outside its CropBox was measured at the MediaBox size. | 2.8 M pixels of slug printed on the sheet; art scaled ×0.47 | same — the box is CropBox ∩ MediaBox when a CropBox is present |
  | 4 | **Transparency `/Group` dropped** from the form XObject. Blend modes and opacity in the page then composite against the sheet, not inside the page's own isolated group. | `/Group` absent on the output form | `carryGroups()` copies the page's Group onto the form after flush; `/Group` and `/Multiply` verified present in the output |
  | 5 | **Marks, fold guides and slug in RGB black.** Through the RIP's colour management that is rich black — four plates under a 0.5 pt line, fringing exactly where the guillotine runs. | `0 0 0 RG` operators | `grayscale(0)` — `0 G` / `0 g`, K plate only |
  | 6 | **Slug never stated the duplex flip edge** the Fiery job must be set to; a wrong choice turns every back 180°. | — | `DUPLEX SHORT-EDGE FLIP` / `DUPLEX LONG-EDGE FLIP` / `SIMPLEX` in the slug |

  Preflight added for conditions that Fiery handles differently from the
  browser (no frequency is claimed — these are the ones found in fixtures and
  in the files that had already gone wrong):

  - **Non-embedded fonts**, listed by name. The standard 14 are only noted
    (Fiery has them); anything else — Arial, Calibri, a brand face — was
    warned in 1.34 and is **refused** since 1.43 (see "Font gate"), because
    the RIP substitutes a different face with different widths and lines
    re-wrap on the press. Walks page and form resources.
  - **Mixed page sizes**, listed by page with what the tool does to each
    (fit-to-trim scaled; a landscape page turned 90° into a portrait slot).
  - **2-page spreads** — pages ≈ 2 × trim width. A bound product is refused
    with a plain message rather than imposing each spread scaled into one
    page; flats get the warning. **Split 2-page spreads** (Product section,
    `spec.splitSpreads`) cuts each spread-sized page at its centre line into
    two pages via `embedPage` with half-width boxes, reader order assumed
    (page 1 alone, then 2|3, 4|5 …). Verified: 8 spreads → 16 pages → the
    expected 8 sheet sides.
  - **Upload size** — the imposed PDF returns through admin-ajax as a form
    POST, so PHP's `post_max_size` applies; past it PHP drops the whole body,
    nonce included, and the endpoint says "Unauthorized". PHP now injects
    `maxUpload` (`wp_max_upload_size()`), the tool refuses with the real
    reason, and `pps_impose_upload` names `$_FILES` error codes.

  Not changed, and why: pattern matrices inside embedded forms follow the
  form matrix per the PDF spec, so gradients land correctly on Adobe PDF
  Print Engine RIPs; unbalanced `q`/`Q` in a customer's content stream cannot
  leak because `Do` saves and restores state around a form; annotations are
  not part of an embedded page (pdf-lib copies Contents and Resources only),
  which is right for print — form fields and links are stripped anyway.

  Regression: every suite unchanged from v1.29 once the deliberate K-only
  colour operators and the new slug token are normalised. Fixture gotcha:
  pymupdf draws with a top-left origin, so its "0.5″ from the corner" square
  is at the top; a hand-written PDF uses PDF coordinates (bottom-left).

  ### Second pass — fool-proofing (1.35)

  Asked to go round again. Everything below was provoked with a fixture and
  measured, in the same harness as 1.34; the engine's content streams are
  otherwise unchanged from v1.29 (the only regression diff is pymupdf splitting
  the new slug token `(13in)` when it extracts text — geometry identical).

  | # | Fault | Measured / verified | Fix |
  |---|---|---|---|
  | 1 | **Inherited page boxes ignored.** A CropBox/TrimBox/BleedBox written on the `/Pages` node (Quark, some print drivers) applies to every page, but the tool read the page dict directly and saw none. | inherited 6×4 CropBox on an 8.5×11 MediaBox imposed as the full 8.5×11, slug area and all | `getPageBox()` reads through `getInheritableAttribute`. Verified: zero magenta (slug-area) pixels in the output; render identical to the same crop set on the page itself. |
  | 2 | **A TrimBox outside the page was trusted.** Some exporters leave a stale TrimBox from a different layout. | TrimBox at (8.33, 8.33)″ on a 6.25×4.25″ page → art located off-page | Rejected with a note ("lies outside the page — ignored; located by page size instead") and the size heuristics take over. |
  | 3 | **JPEG EXIF orientation ignored.** Phone photos store pixels sideways and a tag says "rotate to view"; pdf-lib embeds the stored pixels. The tool auto-rotates to fit the cell, so orientation 6 and 8 (which differ by 180°) came out 180° apart — a duplex piece registers head-to-foot against its back. | orientation 6 and 8 fixtures produced opposite results | `jpegOrientation()` reads IFD0 tag 0x0112; when ≠ 1 the image is decoded with `createImageBitmap({imageOrientation:"from-image"})` and re-encoded upright (q 0.95); the note says so. Untagged files are embedded byte-for-byte, so a **CMYK JPEG keeps its CMYK** — verified: 100 % C background and 100 % K square render as cyan and black, not inverted. |
  | 4 | **Raster resolution never checked.** A 600×400 px JPEG placed at 6×4″ is 100 DPI and prints soft; the tool assumed 300 and said nothing. | — | Effective DPI computed against the size the piece prints at, in whichever orientation it is placed; under 200 DPI warns with the number. |
  | 5 | **Output ink guard.** The generic form of the encrypted-file failure: any future silent embed failure would again produce sheets with no ink and no message. | 16-page all-blank saddle: every side < 0.05 % ink in the art area | After imposition every side of every part is rendered at 24 DPI (well under a second for a 40-side job) and the art area (middle 80 %, so marks and slug don't count) is measured. All sides empty while the source's first page has ink → **refuses**; some sides empty → warning listing them; all empty and the source blank too → "this file may be empty" warning. |
  | 6 | **Gang-combo sizes unchecked.** A gang file of a different trim was fit-scaled into its cell without comment. | — | Each gang file's first page is surveyed; a size that matches neither trim nor trim + bleed in either orientation is flagged. |
  | 7 | **`/UserUnit` ignored silently.** Rare, but a page declaring scaled units measures wrong in points. | — | Warned when present and ≠ 1. |
  | 8 | **Slug flip token was ambiguous** to an operator setting the Fiery job. | — | Now `DUPLEX FLIP ON SHORT (13in) EDGE` — names the edge and its length on the chosen parent sheet. |
  | 9 | **Expired admin session read as "Unauthorized".** WordPress nonces expire after 12–24 h; a queue tab left open overnight failed every action with a message that suggested a permissions problem. | — | `ajaxFail()` maps 401/403 to "the admin session or its security token has expired — reload this page". |
  | 10 | **Perfect bound from a single file with < 4 pages** built a cover from pages that don't exist. | — | Refused with the page count and the two alternatives (separate files, or Guts only). |
  | 11 | **The tool depended on two public CDNs at run time** (unpkg, cdnjs). A slow or blocked CDN meant the prepress queue would not open at all. | — | The six runtime libraries are vendored in `imposition-vendor/` (react 18.3.1, react-dom 18.3.1, @babel/standalone 7.26.9, pdf.js 3.11.174 + worker, pdf-lib 1.17.1 — the same bytes the regression harness has run against since August). `pps_impose_app` rewrites each CDN URL to the plugin copy **only when that file is present at the pinned size**, with `filemtime` cache-busting; the standalone Pages copy keeps the CDN tags. The server directory is **self-provisioned**: the deploy tooling cannot create a sub-directory (`pps_plugin_download_url`/`write_file` refuse a path whose directory does not exist — hit on the first staging deploy), so `pps_impose_vendor_provision()` makes it on first load and fetches each file from its pinned URL, keeping it only if the **SHA-256 and byte count match the constants in `pps_impose_vendor_map()`** (unit-tested with a stubbed WordPress: a tampered response writes nothing and backs off for an hour; a dead network backs off; steady state fetches nothing). Deploy is still two files. |

  Found in review before it shipped: the new guard declared a second
  `INK_DPI`, which under Babel's const→var rewrite would have silently dropped
  the bleed-ink detector from 144 to 24 DPI. Renamed `GUARD_DPI`. Also the
  source is now parsed once for fonts, sizes and UserUnit rather than three
  times, and a raster note can no longer leak from one job into the next.

  Verified in the harness: inherited crop (fixture `fx_inherit`), stale
  TrimBox (`fx_badtrim2`), EXIF 6 and 8 land identically (`fx_exif6/8.jpg`),
  CMYK JPEG colours (`fx_cmyk.jpg`), 100 DPI warning (`fx_lowres.jpg`),
  all-blank saddle warns and does not throw (`fx_blank16`), gang size
  warning, one-page 2-sided flat still refused, UI smoke (accordion, viewport,
  greyscale, slipsheet, download) clean, all 1.34 fixtures unchanged.

  ### Sheet margin and gutters that stick (1.36)

  Reported: "in certain scenarios the sheet margin and gutters don't stick,
  and the preview doesn't capture my customisation". Every scenario below was
  reproduced in the headless UI harness (`ui_gut.mjs`) before it was fixed.

  | # | What happened | Why | Fix |
  |---|---|---|---|
  | 1 | **Imageable margin did nothing** unless the press sheet was "Custom size…". On Auto or 13×19 the box was not even shown. | `sheetOverrideOf()` applied `sheetMargin` only in the custom branch; stock sheets carried a fixed 0.25″. | `marginOf()` + `withMargin()`: the margin is its own control and applies to **every** sheet — auto, preset, custom — through a per-call `SH(key)` lookup inside `computeLayout` / `computeSaddleLayout`. Same key and label, only the printable area moves, so every `sheet.key === "13x19"` rule and the slug/filename are untouched. An **empty box means default**, never 0. A non-default margin is reported in the notes. |
  | 2 | **A typed gutter lost its decimal point.** Typing `0.375` into a gap box produced `0` then `0.375` only if pasted. | The boxes coerced on every keystroke; React rewrites a controlled number input whose partial text (`0.`) does not equal the coerced value, so the caret's text was replaced under the operator. | Gap arrays hold what was typed; `layoutOpts()` coerces once (`gapNum`). Verified by typing character by character. |
  | 3 | **Custom gaps vanished when the grid changed shape** (efficient mode, a sheet or trim change), and the panel stayed in "custom" state with a Reset button and nothing to reset. | The engine (correctly) ignores a gap array of the wrong length and warned "set for a different grid"; the UI kept the stale array. | The UI **resizes** the array to the layout on screen — values kept by position, padded with the layout's own gutter — for the job or for each PB half. No more silent drop, no stale warning after it settles. |
  | 4 | **The Gutter select was dead once per-gap gutters existed**, and changing it did nothing visible. | Per-gap arrays override the uniform value. | While custom gaps are set the select is **replaced** by "custom per gap · uniform"; the uniform button clears the arrays and brings the select back, and picking a Gutter value clears them too and seeds the boxes. One control at a time. |
  | 5 | **Two press-sheet selects** (General → Sheet size, and "Press sheet" inside the manual grid panel) — the first silently overrode the second. | Two paths into one engine key. | The manual-grid select is gone for flats/stickers; the single **Press sheet** now lives at the top of Layout settings with the margin beside it and a live line "Sheet 13×19 · prints 18.5×12.5″ inside a 0.25″ margin". |
  | 6 | **Perfect bound: the guts' press sheet was ignored** unless a manual grid was on AND the job-level sheet was Auto. | `pbGridSpec` emitted `gridSheet` only when `g.on`; the engine consulted it only as a manual-grid candidate. | Each half's sheet is that half's parent-sheet override, always (`pbPartOverrides` sets `sheet`). The select sits in the half's header, manual grid or not; "Job default" falls back to the job-level pick. |
  | 7 | **Perfect bound: editing the guts while the preview showed the cover** — the customisation "wasn't captured" because a different half was on screen. Before artwork there were no Cover/Guts tabs at all. | Viewport part and panel part were separate state. | They are one selection: the panel's Cover/Guts buttons switch the viewport, the toolbar tabs switch the panel, and the tabs exist before artwork (from the live layouts). The job report lists each half's sheet, grid and notes live, so a refused half is explained before a file is dropped. |
  | 8 | **Layout position offset shown in fill mode**, where it is ignored (fill centres on the full sheet). | — | Replaced by a one-line note while fill is on; back when it is off. |
  | 9 | **"Fill full sheet" ignored the margin** (second report, same day): the fill bound was the bare sheet edge, so a typed 0.5″ margin did nothing once fill was ticked, and the slug could be placed in the unprintable margin. | `boundRect()` returned the full sheet in fill mode. | Fill mode now centres the block **inside the imageable margin** — the margin is the operator's statement of what to keep clear, and **0″ means the whole sheet** (how a guillotine layout says so explicitly). A block that would cross the margin is refused with the margin named and the 0″ hint, in the manual-grid, gutter and saddle paths. Sheet line, checkbox caption, panel text and the FILL badge all say "centred, m″ margin". Every fill case in the regression suites had a block inside the default margin, so their geometry is unchanged; the one PB fill case loses a slug that used to sit at 0.1″ from the sheet edge, in the margin the press does not image — now omitted with the usual note. |

  Engine output at the default margin is byte-identical to v1.35 across every
  suite (flats, saddle, PB, PB grid, print-safety fixtures) — the margin path
  is a no-op until the box is changed.

  ### Saved setups (1.37)

  Owner: "I need an easy way to save configurations." A **Saved setups** row
  sits at the top of the controls column: a picker, **Save as…** (prompts for a
  name, suggests one from product, size and sheet), **Update** (enabled only
  once the settings differ from the saved copy — the note under the row says
  "edited since it was saved") and **Delete**.

  - **What a setup holds:** every setting in the controls column — product,
    size, sides, press sheet and margin, offset, gutter and per-gap arrays,
    manual grid (both perfect-bound halves), signature order and copies,
    pattern, orientation, flip and back rotation, bleed and synthesis, art
    inset/scale, creep, spine, guts order, multi-page mode, marks/slug
    switches, greyscale pages, split spreads and slipsheet design. **Not** the
    job's own facts: name, order/item, quantity, per-page bleed overrides,
    dropped files (artwork, back, gang, custom slipsheet).
  - **Applying over a loaded order** keeps the order's product, size, sides,
    spine and PB part — the order is authoritative for those; the setup brings
    the layout. The notice says which.
  - **Where they live:** in wp-admin, `wp_options['pps_impose_setups']` through
    `wp_ajax_pps_impose_setups` (`op=get|save`, `manage_options` + nonce) —
    one list shared by everyone on the queue, last writer wins, mirrored to
    `localStorage` so a failed save still keeps them in the browser (the note
    says so). Standalone (Pages), `localStorage` only. The endpoint sanitises
    to scalars and small nested arrays (depth 4, 500 entries, 200-char
    strings, 200 setups, 512 KB) — nothing in a setup is ever executed.
  - Verified in the browser harness (`ui_setups.mjs`): save, dirty/Update
    gating, apply after changing product and size, persistence across a
    reload, second setup, delete of the selected one only. Endpoint
    round-tripped under a stubbed WordPress: bad JSON and oversize refused,
    malformed entries dropped, depth capped.

  ### Page and sheet sequences — duplicate, repeat, reorder (1.38)

  Owner: "Add a way to duplicate pages, make them repeat for easy folio
  manipulation. Both based on the source PDF and the imposed sheet." Two boxes
  in Specialty settings, one grammar:

  | item | means |
  |---|---|
  | `5` | one page (sheet) |
  | `3-8` | a run |
  | `5x2` | that page twice |
  | `3-8x2` | the run twice (3…8, 3…8) |
  | `blank` | an empty page (sheet) |
  | `all`, `last` | every one once / the final one |

  - **Page sequence (source pages)** — `spec.pageSeq`, applied by the
    `imposePdf` wrapper *after* greyscale (whose numbers refer to the file as
    dropped) and *before* the core, so every product path — flats, saddle
    signatures, both perfect-bound halves — paginates the operator's run. The
    artwork file only; a separate back file and gang files are untouched.
    Verified: `1-4, 3x2, blank, 5-16` on a 16-page booklet → 19 pages (padded
    to 20 by the saddle path), page 3 placed three times, a white page where
    `blank` sits; `1x2, 2x2` on a ganged 2-page flat → each design twice.
  - **Sheet sequence (imposed sheets)** — `spec.sheetSeq`, applied to each
    output part after the ink guard and *before* slipsheets, so a slipsheet's
    sheet number refers to the physical sheets that will come off the press.
    Verified: `1x3` → three identical sheets; `1, blank, 1` → a white sheet
    between; `2x2, 1` on a 4-sheet booklet → 6 sides in that order, viewport
    captions marked `· REPEAT 2`; a slipsheet "before sheet 2" lands between
    the two repeats. On perfect bound it applies to the cover and the guts
    alike. Slugs still carry the original sheet numbers.
  - **Refusal, not skipping.** A number past the end (`1-40` on 16 pages,
    `9` on 4 sheets) and a typo (`p5`) refuse with the count named — a wrong
    folio in a book map prints the wrong page. The live readout under each
    box shows the resolved run (`→ 19 pages (from 16): 1-4, 3, 3, blank,
    5-16`) or the error, and asks for the artwork when `last`/`all` cannot be
    resolved yet; the sheet readout uses `res.sheetsImposed`, recorded by the
    wrapper before any resequencing.
  - **In place, never a copy.** `resequenceDoc()` rebuilds the page tree of
    the *same* document: a repeated page is a new page leaf sharing the
    original's content stream and resources (inheritable attributes copied
    down), then the original leaves are removed. Copying pages into a fresh
    document would drop `/OCProperties` and reprint hidden layers — the 1.2x
    bug — so it is not done that way. Prototyped in node against the vendored
    pdf-lib before it went in: shared content refs, blank pages, reload clean.
  - Not part of a saved setup: a sequence is a fact about one job's pages.

  ### Spread orientation for saddle stitch (1.39)

  Owner: "We have orientation override controls for flat layout, but on
  saddle stitch we need to orientate things differently — a 4×4 booklet could
  go either way." The flats' `forceRotated` already reached `computeLayout`;
  the saddle path ignored it and the select was hidden for saddle, so a
  square-ish spread (4×4 pages → 8×4″) could only lie the way the search
  happened to pick (fewest cuts first: 4 × 1 rotated).

  - **Spread orientation on the sheet** (Layout settings, saddle only):
    Auto · spread's long edge *along* the sheet's long edge · *across* it
    (rotated 90°). Same `spec.forceRotated` key as the flats' Grid
    orientation, so it is saved in setups and applies to a perfect-bound
    half exactly as before.
  - `computeSaddleLayout()` now passes `allowedRot` to every grid pick —
    manual copies, step and repeat, efficient mode, the priced search and the
    best-fit fallback — and says so in the notes ("Spread orientation forced:
    spreads along the sheet's long edge — 2 × 2 on 13×19"). A forced
    orientation that cannot hold the priced count refuses with the
    orientation named and "set Spread orientation back to Auto" as the first
    remedy. Pagination, tumbling and the fold line follow
    `booklet.spreadAlongX`, which already derived from `grid.rotated`, so the
    duplex registration and the fold guides are untouched.
  - Verified: 4×4 booklet → Auto 4 × 1 rotated, *along* 2 × 2, *across*
    4 × 1; a manual 2 × 2 across (8 × 16″) refuses against the 12.5″ margin;
    efficient + across → 6 × 1 on 13×27.5; the 5.5×8.5 booklet forced *along*
    refuses (22″ > 18.5″) and *across* lays out as before; flats' orientation
    behaviour unchanged. UI: the select appears only for saddle, the hint reads
    the live layout ("Now: 2 × 2, spreads along the sheet"), and the report
    carries the note. Harness: `cases_rot.json`, `ui_rot.mjs`.

  ### Orientation per perfect-bound half (1.40)

  Owner: "need something similar for perfect bound." Both halves run through
  the flats pipeline, so the job's Grid orientation already reached them — but
  only *together*, and a cover (11.25×8.5″) and a book block (5.5×8.5″) are
  different pieces that rarely want the same answer.

  - `forceRotated` joins `PB_PART_KEYS`; `pbGridSpec()` emits it from the
    half's `rot` (`default` = inherit the job's Grid orientation, else
    `auto` / `no` / `yes`), so `pbPartOverrides()` overrides it per half
    exactly as it does the press sheet.
  - UI: an **Orientation for the cover / guts** select in the half's header,
    beside its press sheet, with a live "now 3 × 1, rotated 90°" readout; the
    job-level select is relabelled "Grid orientation (job default)". Back to
    automatic resets it.
  - Verified: job-level *across* rotates both halves (cover 2 × 1 rotated,
    guts 3 × 1 rotated); guts *across* with cover *along* → 3 × 1 rotated and
    1 × 1; guts *auto* beats a job-level *across* (2 × 2). UI harness
    `ui_pbrot.mjs`: the select tracks the half being edited, the other half is
    untouched, the report lists both. Harness: `cases_pbrot.json`.

  ### Progress bar (1.41)

  Owner: "add a progress bar for imposition status." The toolbar's "Imposing…"
  is now a determinate bar with the stage in words and the percentage.

  - **One channel.** `imposePdf()` takes an `onProgress(label, frac)` and sets
    a module-level `PROG`; `progress(label, frac)` is called from the wrapper
    (reading, fonts/sizes, greyscale, page sequence, laying out, checking the
    output, sheet sequence, slipsheets, done) and from the core loops (reading
    pages during bleed detection, placing each form/sheet, checking ink on
    each side). **Every report yields a frame** (`requestAnimationFrame`, or
    40 ms if the tab is hidden and rAF never fires) before returning — the
    work is synchronous pdf-lib in long chunks, and a bar that is updated but
    never painted reads as a hang. The proofer's 2026-09-13 lesson, applied.
  - **Monotonic within a run.** Perfect bound runs the core twice, so the
    App clamps the percentage to never decrease; a superseded run's reports
    are dropped by the generation guard. A new run (a drop can trigger two:
    the re-applied trim changes the spec) restarts the bar.
  - **A failure names the stage.** The error banner adds "Stopped while: …"
    from the last stage reported.
  - **Crash found by the test and fixed:** `SheetViewport` kept the previous
    run's pdf.js document for one render after `res` became null (a refusal
    after a success), and read `res.pageLabels` off null — the error boundary
    swallowed the whole tool. Guarded on both.
  - Verified (`ui_prog.mjs`, MutationObserver on the bar's text): 51 distinct
    painted readouts across a 16-page booklet, percentages monotonic within
    each run, placing and ink-check stages seen, bar gone on completion and
    on failure, "Stopped while: Applying page sequence" on a bad sequence.

  ### Parent sheet orientation (1.42)

  Owner, on a refusal ("Manual 1×5 grid of 12.75×3″ needs 12.75×15″ but the
  13×19 … is 19×13″"): "I need the quick and easy ability to flip the
  orientation of the parent sheet." The sheet always lay long edge across;
  a stack of five 12.75″ strips only fits with the sheet stood on end.

  - **Sheet orientation** (Layout settings, beside the margin): Landscape —
    long edge across (as before) / Portrait — stood on end. `spec.sheetPortrait`;
    saved in setups; applies to the job's sheet and every candidate sheet
    (`orientSheet()` inside `SH()` in both layout functions and on the
    override), so manual grids, efficient mode and the priced search all see
    a 13-wide × 19-tall sheet. Same `key`, so every `sheet.key === …` rule
    holds; label gains "↕ portrait"; the filename token gains `P`; the slug
    gains `SHEET PORTRAIT`.
  - **Duplex on a portrait sheet.** The physical short-edge flip turns the
    sheet about the axis parallel to its 13″ edges, which on a portrait page
    are top and bottom — a row mirror in page terms, `mirrorCells`' "long".
    `pageFlipOf(spec, sheet)` swaps the flip in page terms when the sheet is
    portrait; the tumble rule then follows unchanged, and the slug still
    names the physical edge ("DUPLEX FLIP ON SHORT (13in) EDGE · SHEET
    PORTRAIT"). Verified on the crop-mark geometry (identical on both sides
    of a sheet): every front mark on the portrait strip job and the portrait
    4×4 booklet matches a back mark mirrored top↔bottom (14/14, 16/16) and
    none matches left↔right; the landscape cases match left↔right only.
  - The manual-grid refusal now ends "…or stand the sheet on end (Sheet
    orientation: portrait)", and the reverse when already portrait.
  - Verified: 1×5 of 12.75×3″ refuses landscape and lays out portrait
    (13×19 page, block 12.75×15″ jogged to the bottom); 4×4 booklet portrait →
    2 × 2 rotated. UI: select present, sheet line reads "13×19 ↕ portrait ·
    prints 13×19″", viewport taller than wide. Harness: `cases_port.json`,
    `ui_port.mjs`.

  ### A queue load shows its result; the load button cannot scroll away (1.78)

  Owner, 2026-12-03: "the new imposition layout doesn't seem to retrieve the art
  properly from google drive … it's not previewing the imposition and there is no
  impose button … The old layout had a way to just pull in the art and the metadata.
  I want that back."

  Nothing in the download path was broken (`pps-imposition.php` on the server is the
  repo's file, byte for byte; a mocked admin-ajax loads and imposes all six product
  kinds). Two layout faults, both from 1.68 narrowing the main column:

  - **The row button was the last cell of a table wider than the frame.** The queue
    table needs about 750 px (more with real job names and a file picker); the main
    column in a laptop-sized wp-admin frame is 540–700. The table sits in a scroller,
    so "Impose" and "Hide" were behind a sideways scroll. The button is now the
    **first** cell, pinned to the left edge (`position: sticky`), filled, and says what
    it does — `⤓ Load art + spec` (`data-row-load`; `↻ Load again` when already
    imposed). A row that cannot load says why in the same cell (`no spec`,
    `no artwork`, `Drive error`, `not supported`).
  - **The result landed below the bottom of the frame.** After a load, the open queue
    (260 px), the drop zone and the CLEAN card filled the frame; the toolbar
    (Download / Impose all / Send to Drive) and the sheets were under it. Now a load
    **folds the queue** (reopened by its own header, and automatically after a
    successful Send to Drive), the drop zone holding a file is one line
    (`DropZone compact`), the CLEAN card is one row with its explanation as a tooltip,
    and the frame scrolls only if the sheets still lack 320 px of room
    (`focusKey` effect, `window.scrollTo` — the wp-admin page itself is not moved).
    A manual drop inside wp-admin does the same.

  While the file is coming down the job card says `⏳ Fetching "<file>" for order #N
  from Google Drive…` (`data-fetching`), and a failure names the order and the file.

  Harness: `ui_queue.mjs` (13 per frame size at 1100×700, 1300×740, 1280×620 and
  1700×1100: every product kind loads, previews, and has Download + Send to Drive and
  the sheets on screen without scrolling), `q_width.mjs` (the load button inside the
  frame at seven widths from 1000 to 1920).

  **Rule: the control that starts the job and the result it produces must both be on
  screen at a laptop frame — check the layout at 1100 × 700, not only on a wide monitor.**

  ### Quality check of 1.73–1.76 (1.77)

  Owner: "Do a quality check on your last work. Try and find any issues that would
  impede this." Two passes: probes of paths the shipped harnesses never exercised, and
  an independent review of the diff given the code and not the conclusions. Nine faults,
  each reproduced before it was fixed.

  **Would have put the wrong thing on a sheet**

  - **Force greyscale / Rasterise pages / per-page bleed in a variable-data preview or
    `_TEST` file landed on the wrong records.** Those lists are numbered against the
    full merged run, but a preview merges only the records its sheets hold (Collate Cut
    sheets 1–2 of 11 records 4-up = records 1, 4, 7, 10, 2, 5, 8, 11), so "page 4"
    hit whatever sat fourth in the short document. The full run was always right; the
    test file — the thing 1.76 added so a job can be checked quickly — was not. The
    wrapper now remaps the lists through the plan (`per` = pages per record, record →
    its position in `recs`) whenever the merge was capped, and says so.
  - **A progressive JPEG tagged with an EXIF orientation came out turned** under Black
    only: the browser decode used for JPEGs the lossless path cannot take honours the
    tag, a PDF does not. `jpegWithoutExif()` strips APP1 for the decode only.
  - **"Custom pages…" opened prefilled with `1-<pages>`**, which is every page: picking
    it for the back turned the job duplex, picking it for Force greyscale rasterised
    the whole file, before a key was pressed. It opens empty now. And a job the back
    rule had made Duplex stayed Duplex after the back went to None (blank backs through
    the press) — the effect that raised `sides` now lowers it again, only when it was
    the one that raised it (`vdpRaisedSides`).

  **Would have said something untrue about the colour**

  - **"The source's RGB was converted" when nothing was converted** — the RGB merely
    sat on a page the layout never places (Repeat uses pages 1–2; a preview stops
    early). New state `unplaced`: "None of it is on the pages placed here … Nothing was
    converted."
  - **A content stream the scan could not decode was read as "no colour".** Counted
    now (`extra.unread`), its page treated as carrying colour, and named.
  - **RGB the scan still did not see**: Type 3 font glyphs (content streams of their
    own); a bare `/DeviceRGB cs` with no `sc` after it (the initial colour is RGB
    black); an RGB space restored by `Q`; an inline picture indexed over RGB
    (`[/I /RGB …]`); a gradient in a spot colour whose alternate is RGB.
    `countRGBOps()` keeps the q/Q stack.
  - **The `_RGB` leak flag had been weakened in 1.76** to require that the files as
    dropped held no RGB at all, so a job whose RGB was all converted by K-only and then
    gained RGB from Rasterise was not flagged. It keys on the source after this tool's
    own conversions again.

  **Tidying**

  - A variable page with no master under it (a one-page master's back) was still drawn
    through a Multiply blend. Nothing is beneath it to blend with; it is drawn plain,
    so that side carries no transparency for a RIP to composite.
  - A book's colour readout counted "sheets" where it meant sheet sides.
  - The variable file's as-dropped census is cached per file (`VDP_DROP_RGB`) rather
    than rescanned on every run.

  Verified clean by the review and left alone: `jpegLumaOnly()` (185 JPEGs, 0 sample
  differences), the cut-and-stack / each-record planning, the grey branch of
  `stripWhiteFills()`.

  Harness: `qc177.mjs` (25 — one check per finding, the wrong-record cases read back
  cell by cell), `qc176.mjs` (11); every earlier harness re-run; `reg171.mjs` (streams
  of non-variable runs identical to 1.76).

  **Not established:** which kind of RGB the owner's current files carry — they have
  not been seen. The scan now looks in every place a PDF can declare colour that we
  know of, and says so when it could not read something.

  **Rule: a test file must be the full run's sheets, not a short run of its own — any
  list numbered against the whole job has to be carried through the cap.**

  ### The colour scan looks everywhere; Test: first N sheets (1.76)

  Owner, on 1.75: "says no RGB in or out when in fact both have it." Then: "Add feature
  to impose and download xxx number of sheets so I can test faster."

  **Why it could say that.** The census counted two things — image XObjects whose
  `/ColorSpace` is RGB, and `rg / RG / sc / scn` operators — and a PDF can carry RGB in
  eight other places. A file whose RGB lived only in those read "no RGB in or out". And
  for a variable-data job the "source" figure was taken *after* the tool's own K-only
  and Black-only conversions, so a browser print (RGB by construction) read "no RGB in".

  **`rgbScan(doc, pageNos?)`** now does all of it in one walk, each object judged once
  (memo per indirect object and per resource dictionary), returning
  `{images, ops, extra: {jpx, inline, shading, group, spot, lab}, pageHas, pages}`:

  | Where | Counted as |
  |---|---|
  | image XObject, RGB colour space | `images` |
  | `rg RG`, `sc scn` under an RGB space (page, form, tiling pattern, soft-mask group) | `ops` |
  | JPEG 2000 image with no `/ColorSpace` (the colour is in the JP2: `colr` 16 / 18 / not readable) | `extra.jpx` |
  | inline image (`BI … /CS /RGB`, or a named RGB space) | `extra.inline` |
  | `/Shading` resource or shading pattern in RGB | `extra.shading` |
  | transparency `/Group` whose `/CS` is RGB, on a page or a form | `extra.group` |
  | Separation / DeviceN whose alternate is RGB | `extra.spot` |
  | Lab | `extra.lab` |

  `rgbCensus`, `rgbCensusPages` and `rgbCensusSides` are views of it; `rgbWords()` phrases
  a count ("12 images, 168 colour operators, 2 RGB gradients"); `rgbTotal()` is the sum
  every test of "any RGB?" now uses.

  **An RGB blend group is the one that matters most.** A page or form stated as blending
  in RGB composites everything inside it as RGB — DeviceGray type and CMYK pictures
  included — so black-only objects reach the press as RGB. The report says so by name,
  and on a page made Black only the group is rewritten to blend in DeviceGray
  (`grayGroup()` in `stripWhiteFills`, a fresh dict, never a shared one edited in place;
  counted in the BLACK ONLY note).

  **The source is described as dropped.** `dropRGB` (master + back + the variable file
  censused before any conversion, `vdpMergeBytes().rgbDropped`) is what the readout calls
  the source; `srcRGB` (after our conversions) is kept only to decide whether a pass
  *added* RGB. Readout: `no RGB in or out` · `no RGB in this file — the source's was
  converted (12 images, 168 colour operators)` · `RGB in this file on the BACK sides
  only (6 of 6); the fronts carry none — …`.

  **Test: first N sheets.** A number box and button beside Download (`data-test-n`,
  `data-test-download`; Enter runs it): `runImpose(false, n)` caps the run at N sheets
  (`spec.previewSheets = n`, so a variable-data run merges exactly the records those
  sheets hold) and downloads it as `…_TEST<n>of<total>.pdf`. It is a download only — Send
  to Drive always files the whole run — and sheet sequence / slipsheets / blank sheets
  are not in it. Asking for more sheets than the job has gives the whole job under its
  real name; Download afterwards still imposes everything.

  **Verified.** `ui_rgb176.mjs` (23): a hand-built document per kind — each found where
  images + operators = 0; grey / CMYK-black and a greyscale JPEG 2000 not called RGB; a
  master whose only RGB is a gradient and an RGB group no longer reads "no RGB in or
  out"; the browser-print variable job reads "the source's was converted"; test files of
  3 and 2 sheets with the right page counts and names. `rgb_exhaust.py` (an independent
  pymupdf scan of every object) agrees with the tool on the owner's earlier job: nothing
  RGB in the Black only outputs. `reg171.mjs`: content streams identical to 1.75.

  **Not established:** which kind the owner's current file carries — it has not been
  seen. The readout will now name it.

  **Rule: "none" is a claim about everywhere colour can be declared; a census of two
  places may only ever say "none found in images or operators".**

  ### The Colour readout describes the download, side by side (1.75)

  Owner, after using a black-only setting: "I applied that setting and the download was
  rgb." Reproduced with a one-page CMYK master and two-page variable records
  (`q_rgb.mjs`, through the UI's Download button, every route):

  | Setting | What the downloaded file holds |
  |---|---|
  | Black only · Back | no RGB anywhere |
  | Black only · Front | the scans on the backs still RGB (they were not asked for) |
  | Black only · Front and back | no RGB anywhere |
  | Force greyscale · Even | no RGB anywhere |
  | Force greyscale · Odd | fronts grey (master included); scans on the backs still RGB |

  No route produced RGB on the side it was asked to make black. What was wrong was the
  tool's own word for it: the header **Colour** pill and the report said "source carries
  RGB (12 images)" even when the downloaded file had none (Force greyscale · Even) — the
  census was of the source, taken before the pass that removed it — and when RGB did
  remain, nothing said on which side.

  Now `rgbCensusSides(outDoc)` censuses the output once (each XObject judged once, a
  memo per object) and returns which pages still reach RGB; the wrapper folds that into
  `res.rgbCensus.sides = {duplex, front, frontTotal, back, backTotal}` (a duplex flat
  alternates front, back; a book only gets a count). `rgbSideWords()` phrases it. The
  pill (`data-truth-rgb` = `none · converted · front · back · both · some`) reads:

  - `no RGB in or out`
  - `no RGB in this file — the source's was converted (12 images, 0 operators)`
  - `RGB in this file on the BACK sides only (6 of 6); the fronts carry none — 12 images,
    0 operators`

  and the report line gains "In this file: … on the BACK sides only …", or becomes
  "No RGB in this file: the source carried … and all of it was converted to greyscale
  before imposing." A preview says "previewed sheets".

  **Rule: a readout about colour describes the file the operator is about to send — and
  says which side — not the file they dropped.**

  ### A one-page master with a front + back variable file (1.74)

  Owner: "how do I assemble it when the master is 1 page, repeating on the 'front' and
  the variable is two page, with page 1 on the master's front and page 2 on the other
  side of the sheet?" The engine already did this — `vdpMergeBytes()` takes a back rule
  with no master back as "the back is the variable page alone" (a back page the size of
  the master's front, the variable page drawn on it, nothing under it) — but two things
  on the way there were wrong:

  - with Front = Odd / Back = Even set on a one-sided job the output was duplex while the
    **Duplex control still read Simplex**. An effect in `App` now sets `sides = 2` as soon
    as the variable back rule names pages (`vdpRecordCount().twoSided`); the box's Simplex
    option is disabled with the reason and the hint says "set its Back rule to None for a
    one-sided job" (`vdpTwo` prop). Back of the piece (Head to head / Head to toe) and the
    flip edge appear with it.
  - the drop notice for an even page count on a one-sided job now gives both readings:
    N records of one page, or — if each record is two pages — set Front to Odd and Back
    to Even for N/2 records. (With a two-sided job or a two-page master the drop already
    sets Odd / Even itself.)

  The steps: drop the one-page master as the artwork → Variable data on, drop the variable
  file → Front = Odd pages, Back = Even pages → choose Duplex SEF or LEF and the record
  layout style. Verified (`q_onepage2.mjs`, cells read back in Unique and Collate Cut):
  the master under every front and on no back, each record's page 2 alone on the back and
  behind its own front, and the report line "no master back — back is the variable page
  alone".

  ### Black only on the variable pages (1.73)

  Owner: "is it possible to force greyscale in the form of 100% K on certain pages — in
  this case evens?" then "rollout the small new feature." The existing **Force greyscale
  print on pages** could not serve the job: it took typed numbers only, and with variable
  data on it rasterises the *merged* page — master included — at 300 DPI, one full-page
  picture per record.

  **Variable data › Black only** (`spec.vdp.gray` = `none · front · back · both`, Seg
  `data-vdp-gray`, state `vdpGray`, in `SETUP_FIELDS`) converts the variable page's own
  content instead, before the merge, so the master under it keeps its colour:

  - **Pictures** (`grayImagesOnPages()` → `grayImageObject()`, in place, same object):
    - a baseline / extended-sequential 8-bit Y Cb Cr **JPEG is not recompressed** —
      `jpegLumaOnly()` Huffman-decodes the interleaved scan, keeps the Y coefficients
      and writes them back as a one-component baseline JPEG (the source's own
      quantisation table, Annex K Huffman tables, restart intervals handled). The
      result decodes to exactly the source's Y channel; `/ColorSpace /DeviceGray`;
    - a JPEG it cannot lift exactly (progressive, arithmetic, RGB-coded, truncated)
      is decoded by the browser and stored lossless as 8-bit DeviceGray at the same
      pixel size; Flate / uncompressed 8-bit RGB (PNG predictors undone) likewise;
    - an Indexed picture over RGB keeps its pixels — only the palette goes grey;
    - already-grey, stencil, CCITT and JBIG2 pictures are left as they are;
    - CMYK, 16-bit, colour-key-masked or `/Decode`-remapped pictures are **left in
      colour and named**; a picture a colour page also draws is left and counted as
      shared (colour pages are settled first, so nothing is greyed behind their back).
  - **Colour operators** (`stripWhiteFills(…, {grayPages})`): `rg/RG` and `k/K` → `g/G`
    with luma 0.299 / 0.587 / 0.114 (CMYK: `1 − min(1, luma(c,m,y) + k)`); `cs/CS` naming
    an RGB or CMYK space (by name or through the resources — ICCBased N = 3 / 4, CalRGB)
    → `/DeviceGray cs`; the `sc/scn` that follows → `g`. Forms the page draws are
    rewritten with it. Pattern / spot / Lab spaces, shadings and pages with inline
    images are left and counted.
  - Whatever could not go grey is reported as `⚠ BLACK ONLY is incomplete — …`; the
    success note counts pictures by path and the megabytes before / after.
  - A preview converts only the pictures of the records it shows; the full run converts
    them all (663 scans: 13 s). `rgbCensusPages()` gives the source census for the pages
    that stay in colour plus what is left on the converted ones, so the "source carries
    RGB" note falls to what really remains.
  - Slug `… K-only back`; `res.vdp.gray`; the collapsed section summary says
    `black only back`.

  "100 % K" here means **black toner only** — greyscale values on the black channel —
  not solid black. DeviceGray is what a RIP sends to K alone; a Fiery colour setting that
  re-separates grey to four colours would undo that at the press, and is not something a
  PDF can forbid.

  **Force greyscale print on pages** is now a dropdown too (`PagePick`, shared with the
  variable page rules: `select[data-grey-pages]` None · All · Odd · Even · Custom pages…);
  `all / odd / even` are resolved against the file inside `forceGreyPagesBytes()`. Its
  hint points at Black only when variable data is on.

  **Verified.** `ui_jpg173.mjs` (19): 4:2:0 / 4:2:2 / 4:4:4, odd sizes, a 7 × 5 picture,
  quality 100, optimised tables, restart markers, and four of the owner's real scans —
  every sample of the lifted JPEG equals the source's Y channel as libjpeg decodes it
  (0 differing of 2.17 M per scan); progressive, CMYK, one-component and truncated
  files are handed back. `ui_gray173.mjs` (41): a neutral master with a variable file
  carrying baseline and progressive JPEGs, PNGs, red / blue / CMYK type and rules —
  backs rendered at 100 DPI show **0** coloured pixels with Back, fronts unchanged;
  Front and Both likewise; brightness of each picture within 0.3 levels of its colour
  original; text still extractable in every cell; a coloured master keeps its colour;
  hand-built Flate / predictor / raw / Indexed / CMYK / 16-bit / shared pictures and
  every colour-operator form. `audit_gray.py` over the real 663-record run (Collate Cut
  + Black only back, 115 s, 138 MB): every back picture DeviceGray at 1240 × 1754,
  **equal sample for sample to its own record's scan** (so also the right scan behind
  the right address), each once; no coloured pixel on any of the 332 backs; fronts keep
  the master's colour. `reg171.mjs`: everything without Black only identical to 1.72.

  **Rule: to take the colour out of one of two merged files, convert that file's own
  objects before the merge — never rasterise the page they share.**

  ### Variable page rules are dropdowns (1.72)

  Owner: "switch the variable pages front back pattern into a dropdown rather than typing
  'all odd even'." The two boxes in the Variable data section ("Variable pages onto the
  FRONT / BACK") are now selects — `All pages · Odd pages · Even pages · Custom pages…`,
  the back also `None` — rendered by `VdpPagePick`. Only "Custom pages…" shows a text box
  (prefilled `1-<page count>`, same sequence grammar as before: `1-50`, `3, 7, 9`, `5x2`).
  The stored value is still the one string `vdpPageList()` reads, so setups, the spec and
  the engine are unchanged. The custom box stays open while it is being edited (clearing
  it to retype does not close it); a rule set from outside — the file drop, a saved
  setup — closes it. Selectors: `select[data-vdp-front]` / `select[data-vdp-back]` (value
  = the rule), `[data-vdp-front-custom]` / `[data-vdp-back-custom]`. Harness: `ui_vdp.mjs`
  (24).

  ### The master repeats; the records take their own layout style (1.71)

  Owner: "layout style is not available in the variable's art tab. So if I want step and
  repeat on the master and unique collate cut on the variable the imposition tab should be
  able to handle that." 1.69 locked Layout style to Unique whenever variable data was on,
  so a mailing could only come off the cutter sheet by sheet (records 1–2 on sheet 1, 3–4
  on sheet 2 …) and had to be collated by hand.

  **Two styles, said separately.** With variable data on, the Imposition box shows
  `Master · Repeat` (a fact: the master is drawn under every record by the merge) and a
  second control, **Variable records**: `Unique` (gang in order) · `Unique-Collate Cut`
  (cut & stack) · `Each record its own sheet`. The same control sits in the Variable data
  section (`data-vdp-layout`); both write one state, `vdpLayout`, which becomes
  `spec.multiMode` while variable data is on. The master's own Layout style (`multiMode`)
  is untouched and returns when variable data is switched off. A collating style already
  chosen on the box is carried to the records when the variable file is dropped — that is
  what the operator was reaching for. Saved in setups.

  **What each does** (reading order = top row first, left to right):

  | Style | Cell *k* of sheet *s* holds | Sheets per set |
  |---|---|---|
  | Unique | record `s·imp + k` | `⌈N / imp⌉` |
  | Unique-Collate Cut | record `k·D + s`, `D = ⌈N / imp⌉` | `D` |
  | Each record its own sheet | record `s` in every cell | `N` |

  Collate Cut on the owner's job: 663 records 2-up → 332 sheets, pile 1 = records 1–332,
  pile 2 = 333–663; cut the lift, put pile 1 on pile 2's front, and the set is in record
  order. The hint under the control and a note in the job report say this in the job's own
  numbers (`vdpLayoutHint()`), including when fewer records than a full lift leave cells
  empty on every sheet.

  **The preview shows the real first sheets.** A preview merges only the records it needs,
  and for Collate Cut those are not the first few: sheets 1–2 of the owner's job hold
  records 1, 2, 333 and 334. `vdpPlanRecords(spec, total)` works out the record list for
  the previewed sheets in the chosen style; `vdpMergeBytes(…, pick)` merges exactly those
  (`pick` = nothing · a count · a list · a function of the record count) and returns
  `recs`; the wrapper hands the core `spec.vdpPlan = {total, recs}`, and the core plans
  from the **full** record count (`nP`, `pieceOf()`), addressing the merged pages by
  record. So the preview's sheet 1 is the run's sheet 1, and the report, the labels
  (`FRONT 1/332 · CUT&STACK`) and the sheet totals describe the whole job — the wrapper no
  longer rewrites them after the fact. A page sequence or blank-page rule renumbers the
  merged source, so with either active the whole set is merged and the core's ordinary
  preview cap does the limiting. If a planned record were ever missing the core refuses
  with "press Impose all" rather than leave a cell quietly empty.

  **Verified.** `ui_vdp171.mjs` (41): a numbered master/record fixture read back cell by
  cell with pymupdf — Unique `[1,2,3,4][5,6,7,8][9,10,11]`, Collate Cut
  `[1,4,7,10][2,5,8,11][3,6,9]` with the piles reading 1–11, Each `[1,1,1,1]…`; the master
  under every record and in no empty cell; duplex backs carrying the same record mirrored
  across the flip with the back master; previews of 1 and 2 sheets equal to the full run's
  first sheets in all three styles; quantity as sets. `audit_vdp.py … stack` over the real
  663-record output in Collate Cut: 26 of 26 — every address and scan once, on its own
  piece, piles in sequence, scans and master images byte-identical, no white, no RGB black.
  `reg171.mjs`: 19 runs without variable data (repeat/gang/stack/each, 1- and 2-sided,
  previews, a page sequence) and the 1.70 variable-data run are identical to 1.70 in
  report, labels, counts and every content stream; the one difference is intended — a
  variable-data **preview** now reports the whole job (`4 pieces across 2 sheets`,
  `FRONT 1/2`) where 1.70 reported the capped one.

  **Rule: when two files share a piece, each has its own layout style — the master
  repeats, the records collate — and the control says so in two lines, not one lock.**

  ### Large files, and a fidelity audit of the variable-data job (1.70)

  Owner, 2026-11-30: "raise the upload cap, some files are 500mb. Test for fidelity —
  ensure it is ready to use in 12 hours."

  **Filing to Drive — up to 2 GB, in pieces.** The single form POST could never carry a
  150 MB output: `upload_max_filesize` / `post_max_size`, the web server's body limit,
  any proxy in front, and then `pps_gdrive_upload_file()` reading the whole file into
  memory for one PUT with a 120 s timeout. No one setting fixes all four, so a file past
  16 MB (or past PHP's own limit, whichever is lower) does not go that way at all:

  - `pps_impose_upload_begin` — the server opens a Drive **resumable** session for the
    named file (the OAuth token never leaves the server) and keeps its URL in a transient
    (`pps_impose_up_<id>`, 12 h) under a random upload id bound to the user and the order.
  - `pps_impose_upload_chunk` — the tool posts the file in pieces (8 MB, a multiple of
    Drive's 256 KiB rule; `pps_impose_chunk_size()` shrinks it when PHP's limit is under
    9 MB); each piece is relayed straight to the session with a `Content-Range`
    (`'redirection' => 0`, because the session answers **308** while incomplete and an
    HTTP layer that follows redirects mishandles it). Nothing is written to disk and no
    request carries more than one piece. Drive's `Range` header — not the tool's count —
    is the next offset, so a lost or repeated piece resynchronises instead of corrupting
    the file; a timeout or 5xx is followed by a status probe (`bytes */size`) before the
    tool is told where to resume. The last piece returns the file id; the order note and
    the listing refresh follow, exactly as for the single POST.
  - Both hosts (wp-admin nonce, Missive order token) authorise their own way and call the
    same functions in `pps-imposition.php`. `CFG.chunkUpload` / `chunkBytes` /
    `maxBytes` tell the tool the path exists; a site without it keeps the old refusal.
  - Tool: `uploadPdfToOrder(cfg, orderId, filename, bytes, onPct)` is the ONE upload
    function (Send to Drive, bulk impose, CLEAN copy, Retouch) — single POST for small
    files, pieces above; six tries per piece with backoff; an expired session stops it
    and says so; the button reads `Uploading… 42%`.
  - Artwork downloads from Drive: timeout 120 s → 900 s.
  - Gates: `tools-impose-chunk-test.php` + `tools-impose-chunk-mock.mjs` (24 checks: the
    real PHP functions over real HTTP against a mock that keeps Drive's rules — a dropped
    piece, a piece stored but unacknowledged, a lost answer to the final piece, out of
    step, another user, another order, a ragged piece, not a PDF, a 2 MB PHP limit, the
    2 GB ceiling), and `ui_upload.mjs` (16 checks from the browser: 3 MB single POST,
    60 MB and **500 MB** in pieces with SHA-256 equal, five injected faults, an expired
    session, an old server, the ceiling). **Not verified here: a round trip against the
    real Drive API** — no session in this environment can sign in to wp-admin.

  **The engine at that size.** A 417 MB variable file (1,989 records) killed the tab.
  Two copies of every scan were pure waste: pdf-lib's `PDFRawStream.clone()` duplicates
  a stream's bytes each time an object is copied between documents — now it shares
  them (stream contents are never modified in place here; every pass that changes a
  stream registers a new one), and pdf.js was handed a full copy of the file at every
  open — `pdfjsOpen(bytes)` now serves an array of 24 MB or more by **range**
  (`PDFDataRangeTransport`, a copy of only the pieces asked for; small files keep the
  plain path). The merge also drops `spec.vdp.bytes` once merged. A third cost was
  the bleed-ring probe: the flats core rendered every source page that has a bleed
  allowance (`detectBleedInk`, one pdf.js render each, pages never released) — on a
  merged variable source that is the same 5 MB master rendered once per record. For a
  merged source with no bleed synthesis the first page of each side now speaks for all
  (`ringMemo`, keyed source + side), and every probe and every ink-guard side calls
  `page.cleanup()`. Measured in Chromium on the owner's files: 663 records → 332
  sheets, 150 MB, **160 s** end to end (390 s before the probe fix), peak 0.9 GB; the
  same file three times over (1,989 records, 417 MB in) → 995 sheets, **439 MB out**,
  468 s, peak 2.3 GB — where 1.69 killed the tab at sheet 1.

  **What the audit found, beyond the upload.**

  - *The master is not 12.6 × 9.18″.* It is an **A4 card (8.27 × 11.69″) with 0.125″
    bleed, crop marks, colour bars and page information**, exported "with Marks and
    Bleed" and no TrimBox. Read as its page size it printed its own marks inside the
    tool's, reported NO BLEED over art that has it, and priced 1-up where the card is
    2-up — the whole of 1.68's "defaults to 1-up" report. `detectMarksTrim()` (drop
    time, only when nothing better than "exact media size" was found): the page minus an
    equal margin on every side must be a size a shop trims to (`marksTrimCandidates()`,
    `MARK_TRIMS` + the saddle presets, margin 0.28–1.1″), **and** crop marks must
    actually be drawn where that trim says (`confirmCropMarks()`: a 144 DPI render, a
    thin dark line on each trim edge's extension out in the margin, six of eight). Either
    test alone guesses; a full-bleed 9.5 × 12 page and a framed white one both stay
    9.5 × 12. With the A4 trim the existing 1.48 crop takes over: the page is placed at
    100 %, centred, the designer's marks fall outside the bleed clip, the tool's marks
    sit on the real trim, and the layout is 2-up without anything being dictated.
  - *Address type was RGB black.* A browser export sets its type `0 0 0 rg`; a RIP
    separates that into four colours, and 11 pt type shows fringes at the slightest
    misregister. `stripWhiteFills(doc, pages, { white, kNeutral })` now also rewrites
    every neutral DeviceRGB colour (R = G = B) as DeviceGray — black toner only
    (`spec.vdp.kBlack`, default on, a tick in the Variable data section) — and reaches
    the **form XObjects** a page draws, not just the page's own stream.
  - *The merge dropped what `embedPage` drops.* `vdpMergeBytes()` now carries page-level
    transparency groups (`carryGroups`) and optional content (`collectPendingOC` /
    `writeOCProperties`) into the merged source, as the core does for its own embeds — a
    layer hidden in the master would otherwise have printed. Fixture: `fx_master_oc.pdf`
    (hidden black slab: 0.02 % dark pixels on the sheet).
  - *Head direction is a choice the control did not name.* "Back rotation" offered Auto /
    None / 180°, absolute turns whose effect depends on the layout. It is now **Back of
    the piece: Head to head · Head to toe · 0° · 180°** — `spec.backRotate = "toe"`
    resolves to whatever is the opposite of head-to-head for the cell's turn and the
    flip edge. (The owner's variable file stores its letters upside-down, which makes a
    top-fold card open the right way up under Head to head — leave it there.)

  **The audit itself** (`audit_vdp.py`, every record and every sheet of the real
  663-record output, 150 MB, 332 duplex sheets, A4 2-up on 13×19): each front carries
  exactly its records' addresses in order (663/663, 67 of them repeated names resolved
  by position); each back carries exactly its records' scans (663/663 by picture
  digest), on the back of its own address across the flip edge; every scan's stored
  bytes are in the output unchanged (663 image streams identical — not recompressed,
  not resampled); the master's photographs likewise, still DeviceCMYK; every address
  sits where the variable page puts it, measured from the master's own photograph
  (worst error 0.0001″); artwork fonts embedded (the master's, and Arimo for the
  addresses); no white fill left in any variable page; no RGB black left; 1,326
  Multiply graphics states; fronts carry the master's ink (0.44 of the sheet).

  ### Variable data — master + variable per record, white never paints the master out (1.69)

  Owner, 2026-11-30, with a photo of the press sheet: "I tried to impose two pieces of
  art. One to serve as a master and the other as vdp. … the white of the vdp file
  overprinted the master." The master's border survived only in the bleed ring; inside
  the trim was paper white with an address on it. The variable file was a browser
  print — 1,326 A4 pages, HeadlessChrome → pdfcpu, 663 records × 2 pages: every page
  opens with **two full-page opaque white rectangles** (`1 1 1 rg 0 0 794 1123 re f`,
  Chrome's page background), the odd pages carry the address, the even pages a 150 DPI
  scan of a child's letter. Composited over the master — FreeForm on the Fiery, or
  anything else — that white is a real object and paints out everything under it.
  Nothing in the tool could help: the gang combo places files in separate cells and
  nothing strips fills.

  **The tool merges them itself.** `vdpMergeBytes(master, back, variable, spec, cap)`
  builds a new source document whose page *i* is the master's page 1 (and, two-sided,
  page 2 or the back file) with variable page *i* drawn over it in **Multiply** —
  white × master = master, black × anything = black — so a white background cannot
  cover anything. The ordinary pipeline then gangs those pages in order (Unique):
  bleed, duplex, marks, slug, OC, preflight, the ink guard, all as for any multi-page
  flat. Pre-pass position: after the master's preflight, before Retouch, in
  `imposePdfStages`; `spec.multiMode` is forced to `gang`, `sides` follows the back
  rule, the back file is consumed by the merge. Flats and stickers only (books refuse;
  a gang combo refuses).

  - `spec.vdp = { front, back, anchor, dx, dy, rot, scale, blend, stripWhite, pages,
    name }` + `bytes` (added by `runImpose`, never in a setup). `front` / `back` take
    `all · odd · even · none` or the page-sequence grammar (`vdpPageList()`);
    `vdpRecordCount()` is the shared readout and the guard — one front page per
    record, and the back list either empty or the same length, else a plain refusal
    naming both counts. Dropping a file (`onVdpFiles`) sets `odd` / `even` on a
    two-sided job with an even page count, else `all` / `none`, and switches Duplex on.
  - **Position** is in the master page's own frame (as stored, like Retouch): anchor
    (centre, four corners), shift right/down in inches, turn 0/90/180/270 clockwise
    about the variable page's centre, scale % (default 100 — a VDP position is exact,
    so the page is never fitted). A page larger than the master is cut at the master's
    edge; what lands outside the trim goes with the bleed.
  - **Remove white fills** (`stripWhiteFills(doc, pages)`, default on): the page's own
    content stream is re-emitted with every fill painted in pure white (`g 1`, `rg 1 1 1`,
    `k 0 0 0 0`, `sc`/`scn` by operand count, through the q/Q stack) turned into a
    no-op (`f`→`n`, `B`→`S`, `b`→`s`); forms are left alone; a page with an inline
    image is skipped and counted. Needed for **Normal** blend and for a file that still
    goes to FreeForm; harmless under Multiply. The Variable data section also offers
    **⬇ Variable file with white fills removed (for Fiery FreeForm)** — the variable file
    alone, `VDP_NOWHITE_<name>.pdf`; an opaque scan stays opaque and the note says so.
  - The merge honours the preview cap: `vdpPreviewCap(spec)` = `previewSheets × imp`
    records, and the wrapper rewrites `p.preview.total` from the full record count so
    "first 2 of 332 sheets" is true. `res.vdp = { pieces, shown, twoSided }`; filename
    `_VDP<n>`; slug `VDP n records multiply`; the variable file's RGB is added to the
    source census (its scans must not read as "RGB added by this run").
  - Measured on the owner's master with a Chrome-style fixture (two white page fills
    per page, 4 records front + back): master alone 45.1 % of side 1 inked; Multiply
    overlay 45.4 % (master intact, addresses added); **Normal without stripping 4.6 % —
    the owner's print, reproduced**; Normal with stripping 45.4 %. The back carries the
    scan over the master's back. Harness: `ui_vdp.mjs` (15 checks: four engine
    variants, the strip counter (16 fills on 8 pages), the refusals, the preview total,
    the drop defaults, the locked layout style, the truth pill, the live page-rule
    error, the filename flag).

  **Rule: two files that print on the same piece are merged here, in Multiply, before
  anything else sees them — never sent to the press as two jobs to composite.**
  **The 663-record run found a second fault, in pdf-lib.** `embedPage()` makes a fresh
  object copier per call, so every one of the 1,326 merged pages pulled its own copy of
  the 5 MB master form into the output: 4 GB and "Array buffer allocation failed" at
  sheet 1 of 332. `embedPageBox()` now embeds a source flagged `__ppsShared` (the merged
  variable-data document — set in the core when `spec.vdpSlug` is present) through ONE
  `PDFObjectCopier` per source → output, mirroring `PDFDocument.embedPages` one page at
  a time (`PL.PDFPageEmbedder.for` + `PL.PDFEmbeddedPage.of`, pushed onto
  `out.embeddedPages`). Every other source still goes through `out.embedPage`, byte for
  byte as before. The 4-record fixture's output fell from 21.6 MB to 5.3 MB.


  ### The Imposition box — Fiery Impose's panel, always on the box (1.68)

  Owner, 2026-11-27, after dropping a 4-page 320 × 233 mm file (12.6 × 9.18″) that
  came out 1-up with no way to say otherwise: "THERE SHOULD ALWAYS — ALWAYS! — BE AN
  IMPOSITION PATTERN OPTION ON THE BOX … look at the Fiery imposition program and all
  the options available there should be in your design … I should be able to manually
  set the pattern irregardless of any other option. If I want it to be 15-up on a 2×2
  sheet of paper I should be able to do that, preposterousness be damned. Will it work
  in practice? No. But I can dictate it."

  Two faults were under it. (1) `detectTrim()` rounded every measured size to the
  nearest 1/16″, so 12.6 × 9.18 became **12.625 × 9.1875 — a trim larger than its own
  page** — and that 0.025″ pushed a comfortable 2-up into the calculators' pricing
  formula's 1-up (18.5″ usable long, 12.5″ short). `snapT()` now snaps only when the
  value is ON the 1/16″ grid (±0.006″) and otherwise keeps the measured size to
  0.001″. (2) The manual grid existed, but behind a tick inside the Layout section's
  "Manual grid & gutters" panel; the Piece pattern, Position, Gutter, Sides,
  Orientation and Duplex controls were spread over four sections and several of them
  hidden by product.

  The fix is one card pinned to the top of the controls column, `data-sec="impose"`,
  that never collapses, laid out in Fiery Impose's vocabulary:

  - **Layout style** — `Repeat` (step and repeat) · `Unique` (gang in order) ·
    `Unique-Collate Cut` (cut & stack) · `Each page its own sheet` = `spec.multiMode`,
    `data-multi-mode`, always shown (the old control appeared only for multi-page
    files). Books show their binding, greyed.
  - **Columns × Rows** — `data-grid-across` / `data-grid-down`, pre-filled with the
    live layout's grid; typing a number **dictates** the grid outright (`gridOn` with
    no checkbox), seeded from the other axis as it stands. `= N-up · priced M-up` beside
    it; `Back to auto` (`data-grid-auto`) returns to the priced count. Saddle: spreads
    across/down (signature slots); perfect bound: the half the panel is pointed at.
  - **Arrangements that fit** — `fitArrangements()` enumerates every a × d at both
    orientations that fits the printable area at the current gutter (dashed tiles =
    fits only butt-cut; a magenta tile = the dictated grid that does not fit), each
    drawn to scale (`ArrTile`), `data-tile="2x1r"`; a click dictates columns, rows and
    rotation together. `Auto` tile = the priced count.
  - **Rotation** — flats `data-art-rotate` Auto/0°/90°/180°/270° (was a dropdown in
    Job); saddle `data-spread-orient`; perfect bound `data-grid-orient` per half.
  - **Piece pattern** — the six patterns, always visible (greyed for saddle with the
    reason), manual cell editor underneath.
  - **Duplex** — `Simplex` · `Duplex · SEF` · `Duplex · LEF` (`data-duplex`, wrapper
    carries `data-sides` / `data-sheet-flip`) = `sides` + `sheetFlip`; back rotation
    beside it. Replaces the Sides segment in Job and the whole Duplex section.
  - **Position** and **Gutter** (moved from Layout), **Scale %** (`data-art-scale`)
    and **Bleed** (`data-bleed`).

  **Rule: a dictated grid is laid out exactly as typed.** The engine already did this
  for flats and saddle since 1.56 (`footprintCheck` → OVERFLOW); the custom-sheet
  minimum dropped from 3″ to 1″ so the 2 × 2 sheet is legal, and 5 × 3 of 9.18 × 12.6″
  on it produces `IMPOSED_…_15up_custom2x2_OVERFLOW.pdf` with the spill named per edge,
  never a refusal. The priced count is a fact printed beside the grid, never a gate.

  The old "Layout on the sheet" section is now **Layout details** (per-gap gutters, full
  -sheet fill, press sheet / orientation per perfect-bound half); the `GA` grid accessor
  is hoisted to App scope so the box and the panel read and write the same G/setG.

  **Skin, header, inspector (same release).** The tool wears the calculator's skin as
  `proof-ui-draft.html` on `claude/proofer-parity` does: the `--bp-*` palette (light
  default — wp-admin is light — and the calculator's dark palette under
  `data-pps-theme="dark"`, toggle `data-theme-toggle`, remembered in
  `localStorage.pps_impose_theme`), Montserrat for headings and Work Sans for UI, the
  inset segmented control with the cyan thumb, pill chips, the hairline accordion with
  a numbered step disc and a one-line summary of each section while closed
  (`data-sec-summary`). 170 inline colour literals became tokens; a harness check
  resolves every `var()` in both skins. Header: title, status, Order metadata
  reference, theme toggle, and the **truth bar** (`data-truth`) — one pill per fact:
  File, Approval, Colour, Placed = priced / Dictated grid / Mismatch, Overflow, Preview,
  Fonts, Retouch, Security. Right column: the **inspector** (`data-inspector`) — *This
  file* (name, pages, order, detected size, approval, producer, SHA-256), *Findings*
  (`data-findings`: the proofer's condensed check list — Not passed · Notes · Passed,
  one dot and a name per finding, explanation folded) and *Before it leaves* (output
  filename, size, the flags the name carries, Drive state). Three columns at ≥1500 px;
  the inspector drops under the viewport below that; everything stacks under 980 px.

  Harness: `ui_box.mjs` (19 checks: box present, tokens resolve in both skins, fonts,
  segmented control, the owner's file detected 12.6 × 9.18, 1-up auto, 2 × 1 tile
  offered, typing 2 → 2-up download, tile click, back to auto, 15-up on 2 × 2 →
  OVERFLOW with a file) and `ui_briefA.mjs` (25/25 unchanged).

  ### Brief A, release 1: flattened-proof guardrails, RGB diff, two-hash approval, OutputIntent (1.67)

  From `docs/PROOFING_PIPELINE_DESIGN.md` §4 (A.1 and A.4). Order 88056's
  print-ready file was a canvas + jsPDF raster of a vector CMYK export; the
  tool imposed it faithfully and the press got RGB pixels. Nothing here
  refuses — every verdict is a flag the operator can act on.

  - **`inspectFlatProof(doc)`** — a file is a flattened proof when its
    producer/creator says jsPDF, or when every non-blank page's only
    painting is one image XObject drawn once (no text, no vector paint, no
    forms). Both paths are reported separately (a scanner file is flat by
    structure with an honest producer). Warning heads the report, filename
    `_FLATPROOF`, toolbar badge, red banner in the job strip; when the order
    folder holds a raw upload (`rawCandidate()`: a PDF that is not a
    print-ready / clean / imposed / preview, else a retouched file, else a
    raster) the banner offers it with one button → `loadOrder(row, file)`.
    Manual drops are checked too (no offer — no folder).
  - **`rgbCensus(doc)`** — RGB image XObjects (DeviceRGB, CalRGB, ICCBased
    N=3, Indexed over RGB) and RGB colour operators (`rg`/`RG`, and
    `sc/scn/SC/SCN` after a `cs/CS` that set an RGB space by name or through
    the resources' ColorSpace dict), across every page and every reachable
    form, each XObject once. Run on the source (front + back) in the
    preflight stage and on each output part after the ink guard. Source has
    none and output has some → `p.rgbLeak`, red warning, `_RGB` on the
    filename, toolbar badge — today that is exactly Retouch / Rasterise /
    greyscale, which render through an RGB canvas until A.2's CMYK render
    exists. Source with RGB → an informational note. Inline images are not
    counted.
  - **Two-hash approval** — `approvalState(bytes, P, R)`: `verified` (P),
    `raw` (R — the customer's original; amber, `_RAW`, its own banner and
    badge, bulk-impose advisory), `mismatch`, `unbound`, `unverifiable`.
    Queue rows carry `raw_hash` and `proof_profile`
    (`_pps_raw_hash`, `_pps_proof_profile`) from both PHP hosts; empty until
    the proofer writes them, in which case nothing changes.
  - **OutputIntents carried** — `carryOutputIntents(src, out)` copies the
    source catalog's `/OutputIntents` onto each output part with
    `PDFObjectCopier` (pdf-lib copies pages, not the catalog), noted in the
    report. Verified on a fixture with a GTS_PDFX intent through saddle,
    flat 2-sided and both perfect-bound halves.
  - **`loadPdf()` now loads with `updateMetadata:false`** — pdf-lib was
    rewriting `/Producer` to its own name at load, which erased the jsPDF
    signature; every output this tool saves sets its own producer anyway.
  - **`pps-missive-impose.php`** brought onto the imposition branch from
    d4ced0f (same bytes as production), then given the two row fields and
    the `RETOUCHED_` upload prefix with its order note. It serves the same
    tool file, so the banners and the raw-file offer reach the Missive path
    unchanged.

  Verified (`ui_briefA.mjs`, 25, fixtures `fx_cmyk8.pdf` — vector CMYK, 8
  pages, GTS_PDFX intent; `fx_flatproof.pdf` — its RGB JPEG render with
  producer jsPDF; `fx_flatstruct.pdf` — same with a scanner producer;
  `fx_rgbfill.pdf`): detection by producer and by structure; census counts;
  the five approval states; a CMYK source imposes with zero RGB in the output
  and the intent carried; the flat proof flags without a leak; rasterising
  one page of a CMYK book reports RGB ADDED; flats, perfect bound and a
  retouched saddle run through the wrapper; the queue UI shows the banner,
  offers the raw file, swaps to it, and the filename goes `_FLATPROOF` →
  `_RAW`. Note: the inline script passed Babel's 500 KB styling threshold
  (a console note, not an error).

  Still open from Brief A: A.2 CMYK rasters and A.3 re-proof hook (need the
  render endpoint), A.1(4) is done.

  ### Run ceiling raised to 20,000 (1.66)

  Owner: "up the cap from 2000 pages." `SEQ_MAX` governs the page sequence,
  the sheet sequence and both blank-insertion rules; it is now 20,000 items.
  Past it the sequence is still refused naming the limit. Nothing else in
  the tool caps a page count — the per-page bleed overrides list stops at 64
  pages for the UI only.

  ### Blank pages and blank sheets by rule (1.65)

  Owner: "amend to be able to insert blank pages in the pdf and blank sheets
  as well. Easily being able to insert blanks across the file (every other
  page, after ___, etc) — logical stuff."

  The sequence boxes could already do it (`1, blank, 2, blank, …`), but only
  by typing the whole run. Now one **rule shape** says where, for both:

  | rule | pages (source run) | sheets (imposed output) |
  |---|---|---|
  | After… `3, 7, 10-12, last` | ✓ | ✓ |
  | Before… | ✓ | ✓ |
  | Every N (+ "also after the last") | ✓ | ✓ |
  | Start / End | ✓ | ✓ |
  | Pad to a multiple of M (at the end / before the last page) | ✓ | — |
  | count per spot (1–50) | ✓ | ✓ |

  - **Blank pages** — Press prep › "Insert blank pages — into the source
    run" (`spec.blankPages = {mode, list, every, count, tail, padTo,
    padWhere}`). `blankRuleItems(rule, total)` resolves the rule to the same
    items `parseSeq` produces (0 = blank) and `insertBlankPagesBytes` applies
    them through `resequenceDoc` in place (so /OCProperties, fonts and images
    are untouched, as for the page sequence). Runs in the wrapper **after**
    the page sequence, so its numbers refer to the run as it will be
    paginated; a position past the end is an error, never a skip; a rule that
    adds nothing says so. **Pad to 4** is the booklet case — "before the last
    page" keeps the back cover last.
  - **Blank sheets** — the slipsheet inserter grew the same placement rules
    (`slip.when` = after/before/every/start/end, `slip.every`, `slip.count`,
    `slip.tail`) and a **Blank (white)** design (nothing drawn). The card is
    now "Insert blank sheets / slipsheets". `slipTargets()` resolves the
    rule; insertion is highest point first; labels read `BLANK SHEET FRONT —
    BLANK (PAPER WHITE) (after sheet 2)`; the note names the rule and the
    spots. Still after the sheet sequence and on the full run only (preview
    note updated).
  - `RuleNote` gives the live readout under each card against the real
    count (the file's pages after any page sequence; the imposed sheets).
    New fields are setup-saveable (a "blank after every sheet" house rule).

  Verified (`ui_blank.mjs`, 30, `fx_num10.pdf`): every rule's items on a
  10-page run (after `3, last` → `1 2 3 ▢ 4 … 10 ▢`; every page → 19 pages
  without a trailing blank, 20 with; pad to 4 → `… 9 ▢ ▢ 10` before the
  last page; pad to 5 adds nothing; page 11 refuses); the file itself 10 →
  19 pages; a 10-sheet output with a blank sheet every 2 comes out 14 sheets
  with the blanks at positions 3, 6, 9, 12; the UI readouts and the job
  report notes for both cards.

  ### Spot healing — Retouch (1.64)

  Owner: "are you able to add a spot-healing tool … real spot healing across
  the whole art … let's just say that a page is rasterised whenever the tool
  is activated upon it."

  **What it is.** `🩹 Retouch…` in the Artwork section (front file, and the
  back file on a 2-sided job) opens the source page at 300 DPI in a modal.
  Paint over dust, hairs, scratches and stray marks; each stroke is healed on
  release and the strokes are kept per page in points of the raw page frame.
  Undo (Ctrl+Z), Clear page, zoom, brush size (`[` `]`, log slider 0.01–1″
  diameter), page navigation. The modal can download `RETOUCHED_<name>.pdf`
  or file `RETOUCHED_Order-<id>-i<item>_<name>.pdf` to the order's Drive
  folder (the upload endpoint accepts the prefix; the folder listing tags it
  `retouched`, ranked right after `print-ready`; the order note says it is
  not the file the customer approved).

  **The decision that keeps it simple.** A retouched page is **rasterised**
  — the whole page, as "Rasterise pages" does, colour JPEG at 300 DPI — with
  the strokes healed into the pixels first. No mixed vector/raster page, no
  colour step around a patch, nothing for a RIP to misread. The cost is the
  same as the raster pass: that page is no longer vector and its colour is
  RGB. Said in the modal, the hint, the job report and the filename.

  **Where it runs.** `healPagesBytes()` is the first pre-pass in
  `imposePdfStages`, on the SOURCE bytes before greyscale / rasterise / page
  sequence, so every copy of the page on the sheet carries the fix and every
  downstream feature sees an ordinary page; strokes refer to the file as
  dropped. `forceGreyPagesBytes` grew a per-page canvas hook and the render
  moved into `renderPageRaw()` (rotation 0, CropBox view, 300 DPI capped by
  pixel count) which the modal uses too, so a stroke painted in the modal
  and the pass that applies it at impose time cannot disagree. Retouched
  pages drop out of the Rasterise list (they already are). `spec.heal =
  { F: { [pno]: strokes[] }, B: {…} }`; never in a setup; cleared when the
  artwork changes; bulk impose never sends it. Result: `res.retouched`
  (`RETOUCHED p3(4) · back p1(1)`), filename `_RETOUCHED` (composes with the
  other flags), slug token, toolbar badge, note heading the warnings,
  RETOUCHED badge on the Artwork section.

  **The healing itself** (`applyStroke` → `inpaintFMM` → `healTexture`).
  The stroke is painted onto a mask at the raster's scale (round caps, +2 px
  so the blemish's own antialiased rim goes with it), the bounding region
  cut out of the canvas with room for the texture search, and healed in
  place:
  1. **Telea fast-marching inpainting** (`inpaintFMM`): mask pixels filled in
     order of distance from the boundary, each a weighted average of the
     known pixels within 5 px, weighted by direction along the front,
     distance and level-set closeness — isophotes continue into the hole.
     Right on a smooth area; visibly painted on anything with grain, weave,
     halftone or hatching (a cross where the fronts meet, stairs along a
     thin hole — both seen on the striped fixture).
  2. **Texture transfer** (`healTexture`): per tile of the hole (tile =
     brush diameter + 8 px, 16–96), the nearby offset (±1.5 tiles) whose
     pixels best match the KNOWN ring around the tile by SSD, with the
     source pixels for the whole hole known, is chosen, and the hole becomes
     `L(p) + F(p+off) − L(p+off)`: the Telea fill's box-blur low-pass carries
     the local colour, the matched patch's high-pass carries the grain. Tiles
     with no usable ring (a brush bigger than the tile's margin) keep the
     Telea fill. This is what a spot-healing brush does: borrow texture,
     keep colour.
  Measured on a 4×6 gradient with 1 px stripe texture, three dust dots (2.5–4
  pt) and a 0.8 pt hair (`ui_heal.mjs`, `fx_heal.pdf`): dot regions after
  healing mean/sd 118/7.1, 121/7.2, 144/5.1 against clean neighbours
  115/7.3, 120/7.6, 144/5.1 (were 26/47, 28/49, 29/55); along the hair 112/13
  against 102/2.5 beside it (was 2/12) — the stripes continue through every
  spot. Four strokes + the texture search + the 300 DPI raster: 1.9 s.

  **UI harness** (`ui_heal.mjs`, 19): engine pass and note, result token,
  Retouch button present (no back button on a 1-sided job), modal opens and
  renders at the page's aspect, brush slider, dab and drag strokes counted,
  undo, four strokes, RETOUCHED download from the modal, Done, Artwork
  summary, imposed filename `_RETOUCHED`, toolbar badge, job report note,
  discard drops the flag. Found on the way: the stage mounts on the render
  that lands the page, so the first paint has to follow that mount (`rev`
  state) — the canvases were blank until the first stroke.

  **Not here.** Clone stamp, dodge/burn, colour correction, editing text.
  The healed page is RGB (as every rasterised page is); a flat spot or CMYK
  tint on a retouched page prints as its RGB conversion, which is the raster
  pass's known cost, now page-wide by the owner's decision.

  ### The bleed starts at the art's own edge, never at the finished size (1.63)

  Owner, after 1.62: "The finished size shouldn't matter to the bleed
  setting. When enabled the bleed should originate at the trim of the art
  as-is and not the finished page size. The purpose is to correct frequent
  customer mistakes, and mis-sizing the design is a frequent mistake."

  **What was wrong.** The coverage model was one number per art: `ownBleed`
  = the smallest of the four rings between the trim and the page edge,
  clamped at zero, so `covX/covY` were symmetric per axis and the mirror
  axis sat on the finished-size trim. Order 87898's 9.125″-wide pages in a
  9.25″ finished size: the art stops 1/16″ inside the cut on each side, the
  clamp read that as 0, the band mirrored about the cut — white reflected
  onto white — and 1/16″ of paper showed inside the trim on every page. The
  same clamp meant a 1/16″ bleed read as "has bleed" and got nothing, and a
  TrimBox file smaller than the finished size was pre-scaled by the
  difference because the ink probe measured from the finished-size trim.

  **Now, per edge, signed, from the art's own boundary.** `resolveSideArt`
  returns `ownRing {left,right,bottom,top}` (raw page edges, placed inches):
  the distance from the trim to the art's own boundary — its BleedBox /
  TrimBox + bleed when it declares one (`bound`; everything past that is
  slug and is already clipped away), else the page. Positive = the file's
  own bleed on that edge; negative = the art stops inside the finished size
  there. No clamp. `finalizeArtCoverage` adds `covEdge` (per raw edge, with
  every scale factor in) and keeps `covX/covY` only for the refusal that
  guards an operator's inset / scale-down — a file's own shortfall is
  reported, never refused. `placeArt` computes the four coverages against
  the cell it is drawing into (`rawEdgeOf(e, drawRot)` maps each placed edge
  to its raw edge through /Rotate, the cell turn and the pattern), reflects
  about **that** edge and fills from it out to the bleed box: band =
  `bleed − cov(edge)` per edge, no band where the edge already carries the
  full bleed. `EDGE_CYC` / `rawEdgeOf()` are the one edge-mapping helper
  (display ↔ raw ↔ placed); `markRingEmpty()` zeroes the ring on the edges
  the ring probe found empty, per edge now, so a file with bleed on three
  sides and an empty allowance on the fourth gets a fill on the fourth only.

  **Gate.** The synthesizer fires whenever the art's shortest edge carries
  less than the job's bleed (`ownBleed < bleed − SYNTH_TOL`, 0.01″) or an
  inset is set — no bleed, thin bleed, partial bleed, empty allowance,
  mis-sized design — and an edge with full bleed is left alone by the
  per-edge band. A file with full bleed on every edge is untouched by every
  mode (pixel-identical to 1.62 and to Off).

  **Probes.** `detectInkGaps` and `detectBleedInk` measure inside the art's
  boundary (`trimWithinBound` / `artBoundDisp`): a gap is ink shy of the
  art's own edge, or of the cut where the art reaches past it. The mirror
  modes pre-scale a shy edge to reach that line; Scale carries it to
  cut + bleed. A 3.875″ TrimBox in a 4″ finished size used to read as 0.056″
  of shy ink and be pre-scaled ×1.03.

  Verified (`ui_edge163.mjs`, pymupdf fixtures with a different colour band
  on each edge so the band's colour proves which edge it came from, 300 DPI
  profiles across each cut from 0.15″ outside to 0.47″ inside, both builds):

  | fixture (4×6 finished)             | 1.62 Mirror                               | 1.63 Mirror                                          |
  |------------------------------------|-------------------------------------------|------------------------------------------------------|
  | 4×6, no bleed                      | 0.125″ mirror about the cut               | identical                                            |
  | 4.25×6.25, full bleed              | untouched                                 | untouched (Scale too)                                |
  | 4.125×6.125, 1/16″ bleed           | nothing — 1/16″ white outside the art     | 1/16″ mirrored from the art's edge, ring full        |
  | 3.875×5.875, no boxes, ×4 /Rotate  | white strip inside the cut + detached band| continuous: 3/16″ mirrored from the art's edge, every rotation, band colour = adjacent edge colour |
  | 4.5×6.5 with 3.875×5.875 TrimBox + crop marks | white gaps and mark fragments  | continuous, no black anywhere, no pre-scale          |

  Scale mode: uniform factor solved on the short axis (`(h+b)/ink`), so the
  long axis pulls further — measured band widths match to the sample. Order
  87898 (`ui_87898.mjs`): ink continuous from the clip edge (0.125″) through
  the cut on both outer edges; the spine gap closes where the design has ink
  there (page 1 left edge, column 1.00 from the spine out), and stays white
  where the design itself is white at the spine (back cover). `ui_sidebar`
  30, `ui_pick` 17, `ui_orient2` green.

  **Rule: where the bleed starts is a fact about the art, read per edge;
  the finished size only says where the cut is.**

  ### Order 87898: "the bleed addition won't mirror the pages — no reaction" (1.62)

  Owner, trying to impose order 87898 (Armadillo 8-page saddle booklet) with
  bleed added. Three faults, found by loading the order through a mocked
  queue with the customer's real file (`ui_87898.mjs`, `fx_87898.pdf` —
  customer file, do not publish elsewhere):

  **1. The order was the wrong way up, and the refusal swallowed every
  setting change.** The preset's defaults blob carries `customLong: 6.125,
  customShort: 9.25, bindDir: "long"`, so the queue sent the page as 6.125
  wide × 9.25 tall (portrait); every page in the file is landscape (9.125×6.25
  media, 8.875×6 after bleed). The 1.21/1.30 orientation guard refused with
  "Set Page width 8.875″ and Page height 6″", and because every control
  change re-runs into the same refusal, switching Add bleed to Mirror changed
  nothing on screen — the "no reaction". Now `boundOrientationSwap()` runs in
  `imposeCore` before any bound layout: when the artwork's pages are clearly
  the other way up from the spec, the two sizes are swapped (dimensions kept,
  only which is the width changes), the layout is built on the swapped pair,
  and a warning heads the report. The queue load does the same to the size
  boxes with a notice, so screen and engine agree. The in-function guards stay
  as a safety net. Square-ish pages or specs are left alone.

  **2. "Has bleed" meant bleed on ANY axis.** `hasBleed` was `page wider OR
  taller than the trim`. This file into a 9.25×6.125 finished size has 1/16″
  past the trim top and bottom and nothing at the sides, so the synthesizer
  stood down on every page whose top ring carried ink — Mirror fired on 3 of
  8 pages. The coverage model (`ownBleed`) always took the MIN over the four
  sides; the gate now agrees: bleed is bleed on every edge (`minRingPt > 1`),
  and the note names the axis that has none. Mirror now fires on all 8.

  **3. The jog pushed the outer bleed off the sheet.** An 18.5″ spread
  jogged 0.5″ from the right of a 19″ sheet sat at x = 0, so its left bleed
  — synthesized or real — was off the printable area (the report did say
  "outer bleed falls outside the printable area on the left"). `blockOrigin()`
  now centres an axis when the jog would push the bleed off it and centring
  keeps block + bleed inside, with a warning naming the axis; Custom position
  still places by hand.

  Measured on the order's output at 144 DPI (ink fraction in the 0.125″ ring
  outside each spread's trim, page 1, both spreads): Mirror off L 0.00 / R
  0.00 → Mirror on L 0.69 / R 0.65; before fix 3 the left ring was off the
  sheet and read 0.00 whatever the setting. `ui_sidebar.mjs` 30, `ui_pick.mjs`
  17, `ui_orient2.mjs` green.

  Still true for this order and worth the operator's eye: the file is built
  for 8.875×6 with full 0.125″ bleed; the order says 9.25×6.125. At the
  order's size the art is 1/16″ narrower than the trim on each side and the
  mirror fills the gap; at 8.875×6 it needs no synthesis at all.

  ### Orientation on the sheet beside the size, and a priced count that does not fit is placed, not refused (1.61)

  Owner: "When I have an 8.5×11 sheet and I put a 4.25×2.5 object on it, I
  should be able to control the object's orientation within the sheet. It
  should be a dropdown next to the finished size that says 'Landscape on
  sheet' / 'Portrait on sheet' that flips the imposed object without
  flipping the sheet dimensions."

  Reproduced: brochure 4.25×2.5 on a custom 11×8.5 sheet, every rotation
  choice ended in "The calculator priced this 16-up, but 16 pieces … do not
  fit … tick Allow best physical fit" — the priced imp (for the product's own
  13×19) can never fit a smaller sheet, so the control was dead on exactly
  the sheet the owner was using. The 1.56 rule had not been applied to this
  refusal.

  Two changes. **(1)** The priced-count-does-not-fit refusal is gone, flats
  and saddle alike: the most that fits in the chosen orientation is placed,
  `mismatch` is set (badge, slug, warning naming the priced count, the
  placed grid and the most that fits every way), and the "allow best
  physical fit" tick is retired — the behaviour is always on. A piece that
  fits no way at all still refuses, naming how it would. **(2)** The
  orientation control is a dropdown in the **Job** section directly under
  the finished size (`select[data-art-rotate]`, flats/stickers): Auto ·
  Landscape on sheet (W wide × H tall) · Portrait on sheet (H wide × W tall)
  · the two head-down variants — the same `spec.artRotate` values, worded as
  the owner thinks of them. "Landscape" and "portrait" are relative to the
  sheet AS IT LIES, so they mean the same thing whichever way the press
  sheet is turned. Under it, the live readout: "Piece as placed: 2.5 wide ×
  4.25 tall (turned 90°) · 4 × 2 = 8-up on the 11 wide × 8.5 tall sheet ·
  priced 16-up — MISMATCH flagged". The 1.60 segment in the Artwork section
  is removed (one control, where the owner looks for it).

  Verified on real output (`ui_orient2.mjs`, `fx_425.pdf`): Landscape on
  sheet → 11×8.5 page, 6 pieces (2 × 3), text upright; Portrait on sheet →
  11×8.5 page, 8 pieces (4 × 2), text turned; the sheet never changes. UI:
  `ui_orient.mjs` (all five choices, readouts), `ui_sidebar.mjs` (30),
  `ui_pick.mjs` (17).

  ### The controls column, reorganised (1.60)

  Owner: "Improve the UI, reconsider the organization of the options in the
  sidebar to be more sensible. Reconsider whether something needs drop downs
  or not." The 1.33 column had six sections whose names said little (General
  · Layout · Product · Bleed · Specialty · Markings), Layout held everything
  from the press sheet to the duplex flip to the saddle signature rules, and
  twelve of the controls were dropdowns with two to six short choices — a
  dropdown hides the alternatives and costs a click to see them.

  Nine sections now, in the order a job is set up, each with a badge that
  says the one thing worth knowing while it is collapsed:

  | section | holds | badge |
  |---|---|---|
  | **Job** | product, finished size, sides, quantity, name, order # | — |
  | **Artwork** | Crop / Fill / Fit, rotation on the sheet (flats) with the piece-as-placed readout, split spreads, multi-page handling, back-side file, gang combo (flats/stickers) | GANG / N PAGES |
  | **Press sheet** | sheet, custom size, imageable margin, orientation, the sheet line, efficient mode | the forced sheet |
  | **Layout on the sheet** | position, gutter, piece pattern, grid / spread orientation, manual pattern, allow best fit, the manual grid & gutters panel (PB halves inside it) | MANUAL / OVERFLOW |
  | **Duplex** (only when 2-sided or a book) | flip edge, back rotation | the flip edge |
  | **Saddle stitch — signatures** / **Perfect bound — two press jobs** (books only) | saddle: signatures onto the sheet, copies per sheet, creep; PB: which halves, leaves onto the sheet, spine, cover file | the arrangement / the halves |
  | **Bleed** | bleed, add-bleed mode, art scale and pull-off, smart edge detect, streak sampler, per-page overrides | ADD mode |
  | **Press prep** | press safety ticks, rasterise, greyscale, page sequence, sheet sequence, slipsheets, CLEAN copy | ON |
  | **Marks** | crop marks, fold guides, slug | NO MARKS |

  **Segments instead of dropdowns.** `Seg` is a segmented control — every
  choice visible, the current one highlighted, a `data-*` attribute carrying
  the value for the harness — and `Check` is one tick with its explanation.
  Converted: sides, artwork vs finished size, rotation on the sheet, press
  sheet, sheet orientation (labelled from the STOCK as it would lie, "19 wide
  × 13 tall" / "↕ 13 wide × 19 tall"), position, gutter, piece pattern, PB
  grid orientation, saddle spread orientation, flip edge, back rotation,
  signatures onto the sheet, PB part, leaves onto the sheet, multi-page
  handling, add-bleed mode, slipsheet when and design. Where the options
  need a sentence, the chosen one is explained under the segment (pattern,
  signatures, leaves, multi-page, add-bleed, art fit) instead of every
  option carrying its explanation at once. The only dropdown left in the
  column is the nine-way product list. Radios are gone too.

  **Shared figures.** `sheetCtx()` in `App` computes the sheet, margin,
  printable area, piece-as-placed and fill state once for the Artwork, Press
  sheet and Layout sections, so the three never disagree — `dims` is the
  stock as [long, short], never the oriented sheet (the first cut labelled
  the orientation segment from the oriented sheet, so the two buttons swapped
  text whenever portrait was on).

  **Found on the way:** the imageable-margin box started at 0.25″, so the
  1.46 "default margin is 0" decision never applied to a fresh page — every
  job silently ran with a 0.25″ margin unless the operator cleared the box.
  It starts empty now (placeholder 0); setups that saved a margin keep it.
  Gang combo is hidden for books (it was shown for perfect bound, which
  cannot use it). `secOpen` keys are the new section ids; the all/none
  buttons read `SECS`.

  Harness: `ui_sidebar.mjs` — 29 checks: section order and conditional
  sections (Duplex with 2-sided, Book with saddle/PB), every segment switches
  state and its readout (flip badge, art-fit hint, piece-as-placed rotated,
  portrait sheet line, gutter ¼″, custom offsets, cut-and-stack badge, guts
  only hides the spine, ADD MIRROR, slipsheet segments), creep in the Book
  section, the only dropdown is the product list, all/none. `ui_pick.mjs`
  unchanged, 17 green. No engine change: output bytes identical to 1.59.

  ### Any file in the order folder (1.59)

  Owner, 2026-10-18: "to be clear I want it to read any file in the directed
  folder." The queue used to expose exactly one file per line item — the one
  `pps_impose_item_artwork()` matched (the item's `*_print-ready.pdf`, else
  its raw upload, else, for a single-item order, the folder's best PDF). A
  wrong or missing match left the row NO ART with no way through except
  downloading from Drive and dragging the file in by hand.

  `pps_impose_list` now sends every imposable file in the order folder with
  each row — `files: [{id, name, size, role}]`, role one of `print-ready`,
  `pdf`, `raster`, `preview`, `clean`, `imposed`, candidates first
  (`pps_impose_folder_files()`). The Artwork column becomes a select whenever
  there is a choice; the matched file is the default and is tagged
  "· matched", the tool's own outputs and previews are listed last and
  tagged, and a row with files but no match offers the first candidate with
  "no file matched this item — pick checked by hand". Impose loads the pick
  (`loadOrder(row, pick)`): a JPEG/PNG is wrapped exactly as a dropped one
  (`ppsToPdfBytes`), the approval hash is computed on the bytes as filed, and
  an off-match pick says so in the notice ("Imposing "x" — NOT the file the
  queue matched for this item (y)"). The output filename is still
  `IMPOSED_Order-<id>-i<item>_…`, so the per-item IMPOSED badge follows.
  Bulk impose is unchanged: it takes the matched file only and skips rows
  without one — a headless run must never guess. Rows without a `files`
  array (an older host) behave as before. `pps_impose_download` was already
  admin-only and id-based, so no server change was needed to fetch a pick.

  Harness: `ui_pick.mjs` — the tool served from the repo with the vendored
  libraries, admin-ajax mocked with Playwright routes (list, download,
  setups, upload). Checks: a 4-file row gets a picker with roles and the
  matched default; the default downloads the matched id; an alternate PDF
  downloads its id, warns under the select and in the notice, and offers
  Download; a PNG pick wraps to one page (the only complaint being the
  order's 2-sided/1-page one); an unmatched row with one folder file still
  offers Impose and loads it; a legacy row without `files` loads as before.

  ### The perfect-bound cover goes through the same placement rules (1.58)

  Owner's second photo, same hour: the job was a **Perfect Bound** 4×2 ticket
  book, Crop selected, and the cover still showed the ticket design small
  with the customer's crop marks inside ours. `pbBuildCover()` had its own
  placement: it embedded each cover face's whole page box and scaled it to
  fit the 4×2 panel ("fit-to-panel, never crop"), ignoring the TrimBox, the
  fit mode and the 1.57 slug clip — so a 4.47×2.47 page with a 4×2 TrimBox
  came out at 89 % with its marks printed, whatever the select said.

  Each cover face now runs through `resolveSideArt()` → `placeArt()` exactly
  like every other page: TrimBox / BleedBox located, the fit mode applied,
  the file's own slug clipped. The flat is built **with bleed** (page =
  flat + 2 × bleed, TrimBox inset) so the downstream flat run sees real
  bleed instead of synthesising it; each face's bleed runs outward past the
  flat's edges and inward only to the middle of the spine, so two faces can
  never overlap through a narrow spine. Per-face notes ("cover front cover
  (page 1): art located by embedded TrimBox", …) join the cover's report.
  Template-pair covers (already flat) are untouched.

  Verified (`cases_pbcover.json`, the tickets file as a 4×2 book with a
  0.09″ spine): 1.57 render shows the marks and the design at 89 %; 1.58
  shows the design at 100 % with the bleed ring and no marks, in Crop and
  in Fit alike (the located trim equals the finished size, so Fit does not
  scale either). `ui_pbrot.mjs`, `ui_prog.mjs` green. Regression: every PB
  cover output differs (bleed and TrimBox added); guts and every non-PB
  suite content-identical.

  ### The file's own crop marks never print (1.57)

  Owner, a photo of the viewport an hour after 1.56 went up: the 2026 Tickets
  file (4×2 TrimBox on a 4.47×2.47 page with crop marks drawn in the slug)
  imposed into a larger finished size — "see how its crops are contained
  within our crops". Crop at 100 % had re-centred the finished size on the
  file's trim and the whole page, marks included, fell inside the cut.

  A file that declares its trim also declares where its slug starts.
  `resolveSideArt()` now records `art.ownClip` — the file's BleedBox when it
  holds the TrimBox, otherwise TrimBox + the job bleed, or the BleedBox the
  trim was derived from — and `placeArt()` applies it as a second clip
  mapped through the same anchor + s·Rot transform as the art (axis-aligned
  after a right-angle turn, so two corners suffice). Anything outside it —
  crop marks, colour bars, job text — cannot reach the sheet whatever the
  finished size, in every fit mode. Files with no boxes are unchanged (the
  bleed clip and the 1.48 oversize crop already keep drawn marks out when
  the page is at least the finished size; a page SMALLER than the finished
  size with drawn marks and no TrimBox still prints them — nothing in the
  file says where its trim is). Note in the report: "content outside the
  file's own BleedBox (its crop marks / slug) is clipped away".

  Verified (`cases_ownclip.json`, `fx_tickets.pdf`): at 7.5×2.5 Crop the
  ink used to reach 1.515″ from the cell edge (the page edge, marks and
  all); now 2.40″ (the design's own extent) and 0.39″ top/bottom; same at
  4.5×2.5 and in Fit; the 4×2 case is pixel-identical. Regression against
  1.56 content-identical except the ticket cases that now carry the extra
  clip.

  ### Overflow is displayed, never refused; artwork vs the finished size is Crop / Fill / Fit (1.56)

  Owner, two reports on the same day. First: "never show errors like this:
  Gutters make the 2×6 layout 17.18×13.50″ — larger than the 13×19 sheet.
  Reduce gutters or pieces. Stopped while: Laying out — Just display the
  result." Second: "when a file is uploaded to the imposition tool and the
  size is set it is to be rendered as CROPPED — not fill, not contain;
  cropped."

  **Overflow.** Four layout-time refusals are gone — the flats' and the
  saddle's "Gutters make the … layout … larger than the sheet" and "Fill full
  sheet: the block is … but the sheet inside its margin is …", plus the two
  manual-grid "does not fit" refusals (flats and saddle signatures), which
  now lay out the tightest near-miss `fitManualGrid` found. One helper,
  `footprintCheck(grid, totalW, totalH, sheet, warnings, piece)`, compares
  the block with the printable area (the sheet inside its imageable margin —
  the whole sheet at the default 0″) and, when it is bigger, pushes one
  warning that says how much falls off which edges and returns
  `layout.overflow = {w, h, offLong, offShort, boundW, boundH}`.
  `blockOrigin()` centres the block on any axis it overflows (so the spill is
  split evenly between the two edges instead of all landing on one), and
  suppresses the clamp / bleed-outside noise on that axis. The flag reaches
  the operator four ways: a red **OVERFLOW 0.50″ TALL** badge in the viewport
  toolbar (`[data-overflow]`, live before artwork is dropped), the slug line
  (`OVERFLOW block 17.18x13.50in spills 0.000x0.500in off the sheet`), the
  filename (`_OVERFLOW`, composes with `_FONTS` / `_UNAPPROVED`; bulk impose
  files it the same way and lists it in the summary) and the grid panel header
  ("— OVERFLOW (laid out anyway, centred)"). The manual-grid "what DOES fit"
  alternatives are kept as a warning. What is still refused: a trim larger
  than any press sheet, a priced count that does not physically fit (one tick
  — "Allow best physical fit" — or a manual grid), and the cell-count cap.
  Pieces that overflow print cut short at the sheet edge; the tool says so
  instead of deciding for the operator.

  **Artwork vs the finished size** (`spec.artFit`, General settings, in
  setups; replaces 1.48's two-way "Artwork larger than the finished size",
  whose `oversize:"scale"` still maps to Fit for old setups and the harness):

  | mode | what happens when the located art trim ≠ finished size |
  |---|---|
  | **crop** (default) | 100 %, never scaled: a trim rect of exactly the finished size is centred on the art's own trim (TrimBox, BleedBox−bleed, or the page) in raw page space, and the bleed clip takes the rest. A page larger than the size loses its edges (crop marks, slug); a page SMALLER than the size sits inside it with paper white around, and a warning says so and points at Fill. |
  | **fill** | scaled by `max(cellW/effW, cellH/effH)` so the art covers the finished size; the excess on the long axis is cropped symmetrically; the trim rect is re-centred the same way. |
  | **fit** | scaled by `min(…)` to sit inside the finished size — paper white on one axis. Every build before 1.56 did this for every mismatch; it is now an explicit choice. |

  The re-centred trim rect is computed in raw page space from the placed
  size: placed → display (undo the cell rotation) → raw (undo `/Rotate`); a
  rect turned about its own centre keeps that centre, so only the extents
  need mapping. `hasBleed` / `ownBleed` follow from the new rect, so a cropped
  page's cut-away ring is its bleed and a smaller page correctly has none.

  Verified (`cases_artfit.json`, `fx_solid64.pdf` 6×4 solid, `fx_marks45.pdf`
  4.5×2.5 marks for 4×2, `fx_seq16.pdf` booklet): ink measured per cell at
  288 DPI — Crop of 6×4 into 7×5 leaves 0.500″ white on every side; Fill of
  the same scales ×1.25, width cropped 0.25″ each side, height exact; Fit
  scales ×1.1667, 0.167″ white top and bottom; 6×4 into 5×3.5 — Crop fills
  the cell and the whole bleed ring, Fill ×0.875 (height cropped 0.125″),
  Fit ×0.8333 (0.083″ white at the sides); marks file — Crop keeps the bleed
  ring and cuts the marks, Fill ×0.8889, Fit ×0.8 (identical to the 1.48
  "scale" output). Overflow (`cases_overflow.json`, `fx_tk85.pdf`): the
  owner's 2×6 at 0.18 / 0.15 gaps lays out centred at y = −0.25 … 13.25 with
  the OVERFLOW warning; 1×5 of 12.75×3 at 0° (refused since 1.44) lays out
  at −1 … 14; a 3×1 saddle manual on 13×19 and a fill-mode block past a
  0.25″ margin both display flagged. UI: `ui_overflow.mjs` (select present
  and defaulting to crop, badge before and after artwork, filename
  `_OVERFLOW`, no "Gutters make the" / "Stopped while" text, Download
  offered). Regression: every earlier suite content-identical except the
  cases that used to refuse (now files) — the engine for matched-size art is
  untouched.

  ### "Preflight FAILED: page count 4 ≠ 38 sheet sides" (1.55)

  Owner, on a 38-page Canva ticket file imposed one piece per sheet:
  "Preflight FAILED: page count 4 ≠ 38 sheet sides — Stopped while: Placing
  sheet 2 of 2 (preview of 19)". A 1.52 omission: the preview cap was
  applied to the saddle preflight (`2 × Flim`) but the flats' output
  preflight still demanded `D × sides` pages while the preview had built
  `Dlim` sheets. Every multi-sheet flat job (collated "each" or "cut and
  stack" runs, large gang runs) failed its preview; single-sheet jobs and
  booklets were unaffected, which is why the suites missed it. Fixed:
  `Dlim × sides`. Verified on the owner's file (`fx_tickets.pdf`, 38
  pages, 4×2 tickets): preview 4 pages / full 38 pages in per-piece mode,
  2 sheets in gang mode, no preflight failure; `ui_flatprev.mjs`; every
  suite content-identical.

  ### Press safety: the rest of the "fine on screen, wrong on the RIP" class (1.54)

  Owner, once the purple box was gone: "look closely for any error like
  that so it can be patched proactively … ensure no incompatibilities."
  The box was one member of a family: constructs every viewer honours and
  a RIP may not. `pressSafety(doc, what)` now runs inside `loadPdf()` after
  the mask passes, on every source path, and either fixes or names each:

  - **Overprint removed** (default on; "Remove overprint" in Specialty ›
    Press safety, `spec.stripOverprint`). `/OP true` / `/op true` on any
    graphics state → false. A white or light object set to overprint prints
    as nothing on the press while every screen shows it; a digital press has
    exact registration and loses nothing by knocking out. Off → a ⚠ naming
    the count and Acrobat's Simulate Overprinting.
  - **Transfer functions, halftones, black generation / UCR removed**
    (`/TR` `/TR2` → `/Default`, `/HT`, `/BG` `/BG2` `/UCR` `/UCR2` deleted).
    PDF/X forbids them because a RIP may apply them or not — a Photoshop
    transfer curve inverts tones on one press and not the next.
  - **Soft masks the earlier passes could not simplify** that carry a
    transfer function or a non-black backdrop → ⚠ "proof on the press, or
    Rasterise pages".
  - **Zero-width hairlines** (`0 w`, one device pixel, invisible at
    1200 dpi) → 0.25 pt in page and form content streams (default on,
    `spec.fixHairlines`).
  - **Annotations flattened** (default on, `spec.flattenAnnots`). The tool
    used to delete every annotation for safety, which silently dropped
    stamps, comment boxes, drawn shapes and filled form fields from the
    press sheet. Each visible annotation's normal appearance (`/AP /N`,
    the `/AS` state for checkbox-style sub-dictionaries; Link and Popup
    skipped; Hidden and NoView flags honoured) is drawn into the page by
    PDF 32000 §12.5.5 — appearance BBox through its Matrix, mapped onto
    /Rect — appended after the content inside q … Q, with page-local
    Resources (an inherited dict is cloned, never edited). The annotation
    dictionaries are still stripped afterwards: the payload goes, the look
    stays.
  - **Named, not fixed:** JPEG 2000 (`/JPXDecode`) and JBIG2 images and
    16-bit images (PostScript-path RIPs cannot decode them), OpenType font
    programs (`/FontFile3 /OpenType`, older RIPs reject the wrapper), spot
    colours by decoded name (Separation / DeviceN; the press prints the
    alternate).
  - **Rasterise pages (last resort)** — `spec.rasterPages` ("2, 5-6" of the
    source), Specialty › Press safety: `forceGreyPagesBytes(bytes, pages,
    colour)` now also renders in colour, 300 DPI, embedded as an RGB JPEG at
    quality 0.92, replacing the page's content, resources and annotations.
    Nothing is left on that page for a RIP to misread; vector sharpness and
    CMYK fidelity are the price, and the note says so. Job-specific (not a
    setup field).
  - Verified (`cases_press.json`, `ui_press.mjs`, `fx_press.pdf` — a hand-
    written PDF carrying white overprint text with a /TR inversion and a
    halftone, a `0 w` line, a Square annotation with an appearance, a Hidden
    annotation, a Link, a PANTONE 185 C Separation fill and a 16-bit JPX
    image): the imposed output has no `/OP true`, `0.25 w` in the content,
    the red appearance drawn at /Rect (seen in the render), the hidden one
    absent, every note worded as above; toggles off → `/OP true` kept with
    the ⚠; Rasterise page 1 → one DCTDecode image. Every existing suite
    content-identical (none carries these constructs); all UI suites pass.

  ### A TrimBox at the bleed size (1.53)

  Owner's screenshot: "2026_Hamlet_Program_PRINT_5.75x8.75_bleed.pdf", 36
  pages, came in as a 5.75×8.75 book — priced 3/side, placed 1 spread/side,
  MISMATCH badge, and the 1.50 booklet switch did not fire because
  5.75×8.75 is no preset. The designer built the document at the bleed
  size and the export wrote that as the TrimBox; `detectTrim()` trusted an
  embedded TrimBox unconditionally.

  - `detectTrim()` now treats a TrimBox that is exactly one bleed bigger
    than a size the shop trims to (`knownTrim()`: the saddle presets in
    either orientation plus `COMMON_TRIMS` — business card, rack card,
    tabloid, legal, 12×18, 3×12) — and that is not itself such a size, and
    whose inset is the "nicer" number — as the bleed size: the trim is the
    inset. Method text names both sizes and how to override ("type the
    size if the piece really trims at 5.75×8.75″"). A genuine TrimBox at a
    real size, or an odd custom size, is still taken as written.
  - With the trim right, the 1.50 switch fires: Product → Saddle Stitch,
    2 spreads per side, no mismatch. Verified (`ui_hamlet.mjs`) on three
    36-page 5.75×8.75 variants: MediaBox 6×9 + TrimBox 5.75×8.75 (InDesign
    style), TrimBox = MediaBox at the bleed size, and no boxes at all — all
    detect 5.5×8.5 and impose 2-up. Engine untouched (regression identical).

  ### Preview first, impose all on demand (1.52)

  Owner: "add a button for the actual imposition so it doesn't try to run
  immediately. Just auto impose the first two sheets and then a button for
  doing all of them (or upon export)."

  - The automatic run after every change now imposes only the **first 2
    sheets** (`spec.previewSheets`, honoured by the saddle form loop and
    the flats sheet loop; perfect bound inherits it per half). The plan —
    form list, counts, warnings, parity preflight — is still the whole
    job's, so every readout describes the full run; only the pages built
    are capped. A result built that way carries `preview: {shown, total}`,
    `sheetsImposed` keeps the full-run figure, and the sheet sequence /
    slipsheet passes wait for the full run (noted). A job of 1–2 sheets is
    complete at once and shows no preview.
  - Toolbar on a preview: amber badge **PREVIEW · first 2 of N sheets**,
    **⚡ Impose all N sheets**, and Download reads **Impose all & download**.
    `runImpose(full)` is the one run function (the effect calls it capped;
    the button, Download and Send to Drive uncapped); `ensureFull(i)`
    returns the full result for the part on screen, re-running when what is
    on screen is a preview — so **a preview can never be downloaded or
    filed to Drive**. Bulk impose from the queue was already uncapped.
  - Verified (`ui_preview.mjs`): a 16-page booklet previews 2 of 4 forms (4
    sides on screen); Impose all gives 8 sides and the plain download label;
    a margin change drops back to a preview; Download from a preview
    delivers an 8-page file and leaves the full run on screen; a 1-form job
    shows no preview. `ui_seq` and `ui_bookdrop` updated for the label; the
    uncapped engine is content-identical to 1.51 (180 pages).

  ### The purple box, second pass: vector soft masks become clipping paths (1.51)

  Owner, after 1.49: "Still getting purple box." The luminosity rewrite is
  exact but still a soft mask — it depends on the RIP honouring soft
  masks, and the Fiery cannot be exercised from here. A soft mask whose
  group is nothing but filled vector paths, with no /TR or a hard
  threshold /TR, is EXACTLY a clipping path: the one construct every RIP
  has executed since PostScript level 1, with no transparency for a
  flattener to get wrong.

  - `flattenVectorMasks(doc, what)` runs inside `loadPdf()` before the
    luminosity converter. For every page and form XObject it looks at the
    ExtGStates in that stream's Resources; each `/S /Alpha` mask whose
    group `maskClipSegments()` can read as pure fills (`m l c v y h re` +
    `f`/`f*`/`b`/`B`, one fill rule, `q/Q/cm` tracked, the group's /Matrix
    and /BBox applied, only no-op `gs` inside; anything else — strokes,
    nested clips, text, images, shadings, opacity, mixed rules, a non-step
    /TR — leaves it to 1.49's converter) is turned into a clip: in the
    content stream `/E3 gs` becomes `/E3_ppsclip gs` (the same ExtGState
    without its SMask) followed by the BBox and the mask's paths in the
    current coordinate system and `W n`. A clip set after `q` dies at the
    matching `Q` — the lifetime the SMask had. Page contents are replaced;
    a form's stream is rewritten in place. Note: "2 soft-mask uses
    flattened to clipping paths — … no transparency left for the RIP to
    drop."
  - Bug found by the pixel compare on the first cut: segments were emitted
    operator-first ("m 0 0"); PDF is postfix ("0 0 m"). Fixed; the compare
    then dropped from 515 k differing pixels to 22.7 k of 2.47 M (0.9 %,
    all at the letter edges: clip edges versus mask coverage), and the
    headline crops are indistinguishable by eye.
  - On the customer's file the imposed output still contains the (now
    unused) luminosity dicts the 1.49 pass leaves in the resources; the
    content streams no longer reference them. Every existing suite
    content-identical; UI suites pass.
  - If the press STILL prints the box after re-imposing with build 1.51
    (check the chip and the "flattened to clipping paths" line in the Job
    report), the cause is not transparency at all and the next suspect is
    the ICC-based RGB colour space of the fill (`/C1 [/ICCBased …]`) on
    the RIP's colour path — report back with that build's file.

  ### A dropped booklet imposes as a booklet (1.50)

  Owner: "When I drop a 8.5×5.5 saddlestitch book design in, it should
  automatically be laid out 2-up, ready to print." The standalone tool
  opens on Brochure / Flat, so a 16-page booklet dropped there imposed
  page 1 step-and-repeat (with a "set Multi-page file to gang" hint).

  - In the drop handler's no-order branch: a file of **8 or more pages**
    whose detected page size (as it lies, width × height) matches a saddle
    preset (`SADDLE_PRESETS` — the live `size_presets` in wp-admin, the
    embedded table standalone) switches Product to Saddle Stitch, keeps
    the page as width × height (5.5×8.5 and 8.5×5.5 are different books
    and both are presets), forces 2-sided, and the normal saddle run lays
    it out at the priced count — 4 pages per side = 2 spreads per side =
    "2-up". Notice: "'x.pdf' is a 16-page file at 8.5×5.5″ — a saddle-
    stitch booklet size — so Product is now Saddle Stitch and it imposes
    2-up (2 spreads) per side in printer spreads, ready to print. Set
    Product back to Brochure / Flat if these are separate flat pieces."
    A count that is not a multiple of 4 is padded by the saddle path as
    before and the notice says how many blanks.
  - 4–7 pages at a booklet size only get a hint ("choose Saddle Stitch if
    this is a 4-page booklet") — a 4-page file at 8.5×5.5 is as likely a
    folded card. A 2-page file still means front + back. An order from the
    queue is untouched: its spec is authoritative.
  - Verified (`ui_bookdrop.mjs`): 16-page 5.5×8.5 and 8.5×5.5 fixtures
    both switch, keep their orientation, and download as
    `…_saddle_2spread_13x19.pdf`; a 2-page 6×4 flat stays a flat. Engine
    untouched.

  ### A dark box around a headline on the press, not on screen (1.49)

  Owner, with the source and the imposed file: "when I impose this file it
  looks fine but when it prints there is a dark purple box around 'How to
  Get Your School a Better Campus Calendar'."

  The source (a Canva export) draws that headline's plum offset copy as a
  solid dark-purple RECTANGLE (`457 113 179 158 re f`, 2.5×2.2″) painted
  through an ExtGState soft mask of type **/Alpha** whose group paints the
  letter outlines (`/SMask << /S /Alpha /G 10 0 R /TR {0 gt {1}{0} ifelse} >>`).
  Acrobat, pdf.js and MuPDF honour alpha masks, so every screen shows the
  letters; most RIPs ignore /S /Alpha and print the fill unmasked — the
  box. The page is also wrapped in a second alpha mask (a full-bbox black
  rectangle: a no-op). The tool had copied both through untouched.

  - `convertAlphaMasks(doc, what)` runs inside `loadPdf()` (every source
    path). It walks every object for an `/SMask` dict with `/S /Alpha` and
    rewrites it as `/S /Luminosity /BC [0]` (the /TR kept) over a COPY of the
    mask group with every colour operator stripped and `1 g 1 G` set at the
    top (`whitenedForm()`, a content tokenizer that understands strings,
    hex, arrays, dicts and nested form XObjects, which are copied the same
    way; the group gets `/CS /DeviceGray`). Alpha mask value = coverage ×
    opacity; white-on-black luminosity = the same number, so the rewrite
    is exact. A mask group that paints an image, a shading or an inline
    image cannot be recoloured by stripping operators — it is left alone and
    named in a ⚠ warning (expect a box; ask for a flattened export).
  - Warning on success: "artwork: 2 alpha soft masks (/S /Alpha — a
    Canva-style export) rewritten as luminosity masks. Screens honour alpha
    masks; most RIPs ignore them…". The original is never edited; the
    imposed output and the CLEAN copy carry the rewrite.
  - Verified on the customer's file (`fx_canva.pdf`, `cases_canva.json`):
    output has 0 alpha masks and 3 luminosity dicts, the whitened groups
    start `1 g 1 G` with no colour operators left; a MuPDF render of the
    v1.48 and v1.49 impositions at 100 DPI differs in **0 of 2,470,000
    pixels**; every existing suite content-identical; UI suites pass.
    Not verifiable here: the Fiery itself — but luminosity masks with a
    black backdrop are what InDesign exports, and the press has printed
    those for years.

  ### Pages larger than the finished size: crop at 100 %, not scale (1.48)

  Owner: "when I input a set of pages that measure 4.5×2.5 with crop marks,
  but then I want to enter the finish size 4×2 it wants to scale them to
  within the 'new' image area rather than crop to size."

  `resolveSideArt()` located the trim by TrimBox, BleedBox, "page = trim +
  2×bleed" or "page = trim", and for anything else took the whole page as
  the trim and fit-scaled it — a 4.5×2.5 page with marks printed the card
  at 80 % with the marks inside the cut. Prepress places such a page at
  100 %, centred on the finished size.

  - New branch, before the fallback: a page larger than the finished size on
    both axes with no box to say where the trim is gets its trim rect
    centred on the page at exactly the finished size (orientation follows the
    page's displayed orientation; `/Rotate` honoured), scale 1. The bleed
    clip then takes the ring around it and the crop marks beyond the bleed
    are cut away. Note: "page 4.50×2.50″ is larger than the 4×2″ finished
    size — placed at 100% and CROPPED to it, centred (0.250″ and 0.250″ off
    each edge; crop marks and slug beyond the bleed are cut away)…".
  - `spec.oversize` — **Artwork larger than the finished size** (General
    settings, under the size boxes; in setups): "Crop to the finished size
    at 100%, centred" (default) / "Scale the whole page down to fit" (the
    old behaviour, for a file that was not built centred on the finished
    size). A page SMALLER than the finished size on either axis still
    scales — there is nothing to crop.
  - Verified (`cases_oversize.json`, `fx_marks45.pdf`: 4.5×2.5 page, blue
    to the 4.25×2.25 bleed box, marks in the outer ring): crop mode places
    the blue exactly to the cell's bleed clip (0.625″ = clip x0) at scale 1
    with `hasBleed` true and no marks on the sheet; scale mode places it at
    ×0.8 starting 0.222″ inside the trim with `hasBleed` false — the old
    result. Rotated grid (artwork 90°, 4 × 2) crops the same. Engine output
    content-identical to 1.47 on every existing suite (none of them hit the
    fallback branch with an oversize page).

  ### "Invalid header in flate stream: -1, -1" (1.47)

  Owner pasted that line and nothing else. It is pdf-lib's stream decoder
  (pdf-lib ported pdf.js's FlateStream; the vendored pdf.js does not carry
  the string) reading a `/FlateDecode` stream that has ZERO bytes — both
  header reads return −1. Some exporters write a blank page exactly that
  way (`/Length 0 /Filter /FlateDecode`), and pdf-lib only decodes a page's
  content when it EMBEDS the page, so the message surfaced at impose time
  with no file, no page and no fix in it. Reproduced with a hand-written
  2-page PDF whose page 2 is such a blank: 1-sided imposed (page 1 only),
  2-sided and gang refused with the bare message.

  - `repairPageContents(doc, what)` runs inside `loadPdf()` — every source
    path: artwork, back file, gang files, the CLEAN copy, the queue. Each
    page's `/Contents` (single or array) is walked; a filtered raw stream
    with zero bytes is dropped (the page keeps its other streams, or gets an
    empty raw stream), and the file carries `__ppsRepairNote`, which the
    stages push as "⚠ "artwork": page 2 has an EMPTY compressed content
    stream — the exporter's way of writing a blank page — and is imposed
    blank. If that page should carry art, the export is broken; re-export
    and check page 2 before it prints." A back that should not be blank is
    therefore never printed blank quietly.
  - A NON-empty stream that will not decode is real damage: the load
    refuses "<file> page N: its content stream cannot be decompressed
    (<decoder reason>). The file is damaged or was cut short on export — a
    RIP would fail on it the same way. Re-export …" — by file and page,
    never a blank in its place. The back-file and gang-file preflight
    blocks re-throw it like the font gate.
  - The viewport's pdf.js load now catches a rejection (it was an unhandled
    promise).
  - Verified (`cases_flate.json`): empty-stream fixture imposes 2-sided,
    ganged and as a back file with the page-2 note; corrupt-stream fixture
    refuses as artwork and as a back file naming page 2 and the decoder's
    reason; all UI suites pass; engine output content-identical to 1.46 on
    every existing suite.

  ### Default imageable margin is 0 (1.46)

  Owner: "set default imageable margin to 0." `SHEET_MARGIN` is 0 and every
  stock sheet's usable area is the whole sheet (13×19 → 19×13 printable,
  13×27.5 → 27.5×13, 12×18 → 18×12). The margin box, setups and the
  per-job override work exactly as before; an operator whose press needs
  its edges kept clear types the margin or saves it in a setup. The priced
  imp functions carry their own 18.5″ constant, so pricing parity is
  untouched. Consequence to know: marks and the slug now sit at the sheet
  edge by default, where a press that cannot image its outer 1/8″ will
  clip them — that is the operator's margin to set. Every UI suite passes;
  engine output changes for every job (the printable area moved), which is
  the intent.

  ### Stale result under a refusal, and the sheet/piece in plain W×H (1.45)

  Owner, after 1.44: "still not working correctly. GET IT WORKING. IT IS
  VERY FUCKING SIMPLE … Sheet: 13x19 or 19x13. Piece: 12x3 or 3x12."

  Reproduced by driving the wp-admin queue with a mocked bridge
  (`ui_wpflow.mjs`: mocked `pps_impose_list` / `pps_impose_download` /
  `pps_impose_setups`, a 12×3 brochure order, the artwork in both page
  orientations). What the operator actually saw on loading the order:

  - **A wrong file offered for Drive under a red refusal.** The priced path
    refuses (8-up was priced; at most 5 or 6 fit), so the layout is null and
    the regenerate effect returned early with `setResult(null)` — **without
    bumping `genSeq`**. The run that had already started under the previous
    spec (the tool's default 11×8.5, because the order's size lands in the
    debounced spec 450 ms after the artwork does) then finished and put
    "Download IMPOSED_11x8.5_2up_13x19.pdf" — the customer's 3×12 art
    fit-scaled ×0.9 into letter cells, "preflight passed" — with a
    Send-to-Drive button, directly under the refusal. Two fixes: the early
    return now invalidates in-flight runs (`++genSeq.current`, busy/progress
    cleared), and the effect never starts a run while the spec is still
    settling (`if (spec !== debSpec) return;` — it re-runs when `debSpec`
    catches up), so a drop or an order load no longer produces a first
    imposition under the wrong size at all.
  - **The priced refusal names the most that fits, every way.**
    `physicalFitOptions()` (both sheet orientations × both artwork rotations
    at the current margin, best counts first) feeds "The most that fits: (1)
    6-up as 6 × 1 with the artwork 3 wide × 12 tall (90°) on the 13×19 sheet
    lying 19 wide × 13 tall; (2) 6-up as 1 × 6 … lying 13 wide × 19 tall; …"
    followed by the two ways to run it (manual columns × rows, or Allow best
    physical fit) and the MISMATCH note.
  - **Everything in width × height, as it lies.** Sheet orientation reads
    "19 wide × 13 tall (landscape)" / "13 wide × 19 tall (portrait)";
    Artwork rotation reads "12 wide × 3 tall (0°)", "3 wide × 12 tall (90°)",
    "…, upside down (180°/270°)", "Auto — 12 × 3 or 3 × 12, whichever fits",
    all computed from the job; the sheet line reads "Sheet 13×19 lying 19
    wide × 13 tall · prints 18.5×12.5″"; refusals read "1 column × 5 rows of
    the artwork 12 wide × 3 tall (0°) needs 12.00 wide × 15.00 tall, but the
    13×19 sheet lying 19 wide × 13 tall prints 18.5 wide × 12.5 tall inside
    its 0.25″ margin" (`stockOf`/`sheetWH`/`sheetWords`/`pieceWords`). The
    words "long edge", "landscape" as a bare adjective and "PORTRAIT" are
    gone from every message an operator reads at the press.
  - Verified: `ui_wpflow.mjs` (order load → refusal with fits, **no download
    button**; portrait 1 × 5 → 5-up file `…_13x19P.pdf`; landscape 5 × 1 at
    90° → 5-up file), both artwork orientations; the imposed images inspected
    by eye (5 rows of upright 12×3 art on the portrait sheet, 5 upright
    columns on the landscape sheet, backs turned for the flip); all eight UI
    suites pass; engine output content-identical to 1.44 (169 pages, seven
    suites).

  ### Artwork rotation on the sheet, and refusals that say what fits (1.44)

  Owner, after 1.42: "That layout still doesn't fix the problem. Imagine
  you're me; working late trying to set up a job and my imposition software
  is giving me everything but the very basic options I need. Give me the
  ability to rotate not just the parent sheet but the artwork itself on the
  sheet. I need one column of 5 rows and right now that isn't possible."

  What was actually in the way: the piece's orientation in its cell was
  chosen by the tool (a tri-state "Grid orientation" buried in the pattern
  row, whose "rotated" meant nothing to an operator thinking about the
  artwork), columns × rows counted a piece the operator could not see, and
  the refusal said only what did NOT fit. Five 12.75×3″ strips fit two ways
  — 5 × 1 with the art turned 90° on a landscape sheet, or 1 × 5 with the
  art at 0° on a portrait sheet — and the tool named neither.

  - **Artwork rotation on the sheet** (Layout settings, beside Sheet
    orientation; flats and stickers): Auto / 0° (long edge along the sheet's
    long edge) / 90° (across) / 180° (as 0°, head-down) / 270° (as 90°,
    head-down). `spec.artRotate`; `artRotateOf()` maps it onto the engine's
    `forceRotated` (0/180 → "no", 90/270 → "yes") plus a new `artTurn` flag
    that `buildCells()` adds to every cell's `patRot` on top of the piece
    pattern, so 180° composes with head-to-head etc. and the backs follow
    through the duplex flip as any pattern does. Saved in setups. Saddle
    keeps its Spread orientation select and perfect bound its job-default +
    per-half tri-state; a flat job sends `forceRotated: "auto"` so a stale
    tri-state (from a setup or a product switch) can never force a flat.
  - **Piece as placed** readout under the Layout head — "3×12.75″ (rotated
    90°) · 5 columns × 1 row · block 16.00×12.75″ on the 19×13″ sheet" — and
    the same on the manual-grid panel header, so columns × rows count what
    is on screen.
  - **Refusals name the alternatives.** `manualGridAlternatives()` tries the
    same count as a×d and d×a, at 0° and 90°, on the sheet landscape and
    portrait, at the current margin and then 0.125″ and 0″, and the message
    ends "5 pieces DO fit as: (1) 5 × 1 with the artwork at 90° (3×12.75″ as
    placed) on the 13×19 landscape; (2) 1 × 5 with the artwork at 0° … on
    the 13×19 PORTRAIT. Set Sheet orientation and Artwork rotation in Layout
    settings to match." At the default 0.25″ margin the same job lists both
    "at a 0.125″ margin", which is the real reason a 12.75″ piece would not
    go on a 13″ edge. When nothing holds the count even at 0″ it says so.
  - Verified (`cases_artrot.json`, `ui_artrot.mjs`): both hinted layouts lay
    out when followed; 180° sets every `patRot` to 180 and warns; 270° =
    rotated + 180; head-to-head + 180° gives rows 180/0/180; Auto/0°/90°
    reproduce the tri-state (90° on a priced 9-up still refuses as the forced
    orientation always did); select present for flats only. Engine output
    with the control on Auto is content-identical to 1.43 (141 pages across
    five suites).

  ### Font gate (1.43)

  Owner: "ARE YOU, in imposition, able to inform us that a customer's font is
  named, not embedded, and not a font that you can reference?" — yes, and a
  warning buried in the report was the wrong answer to "seems like a gigantic
  vulnerability". A font that is only NAMED in the PDF (a `/Font` with no
  `FontFile`/`FontFile2`/`FontFile3` in its descriptor) is not in the file,
  not in this tool and not on the Fiery, which substitutes silently; the
  text re-wraps or changes on press and nothing anywhere reports an error.

  - **Refusal by default.** `fontNotes()` throws `FONTS NOT EMBEDDED in
    <artwork | back file | gang file "x">: <names>` with the plain
    explanation and the customer-facing fix (PDF/X-4 / "embed all fonts").
    Checked on the artwork, the back file and every gang file (the gang
    loop and the back-file `try` used to swallow everything; they now
    re-throw the gate). The standard 14 stay a note — every RIP has them.
  - **Override, per job, never quiet.** The refusal banner offers one tick,
    "Impose with missing fonts" (`spec.allowMissingFonts`). With it the run
    goes through and: the warnings carry `⚠ FONT OVERRIDE — …`, the result
    carries `res.fontsMissing` (on every perfect-bound part too), the
    filename gets **`_FONTS`** before `.pdf` (composes with `_UNAPPROVED`:
    `…_FONTS_UNAPPROVED.pdf`), the toolbar reads "FONT OVERRIDE" instead of
    "preflight passed", and a red card names the fonts with a "Revoke
    override" button that brings the refusal back. The tick is App state
    only: **not in `SETUP_FIELDS`** (a setup cannot pre-approve missing
    fonts) and **reset whenever `art`, `backArt` or `gangFiles` change**, so
    one job's yes cannot leak into the next drop.
  - **Bulk impose never overrides.** The queue path builds its spec from
    `specFromRow()`, which has no such key, so an order with a named-only
    font fails its row, is listed in the failures, and nothing is filed to
    Drive. Imposing it means opening the order and ticking the box with
    the names on screen.
  - Verified (`cases_fontgate.json`, `ui_fonts.mjs`): `fx_calibri.pdf`
    refuses as artwork, as a back file and as a gang file, each naming its
    role; with the override it imposes with `fontsMissing: ["Calibri"]`,
    the `_FONTS` filename and the red card; revoke restores the refusal;
    dropping a different file drops the tick (`fx_fonts.pdf`, standard-14
    only, imposes clean with no flag); re-dropping the Calibri file refuses
    again; `specFromRow` carries no override. Engine output for files with
    embedded fonts is content-identical to 1.42 (138 pages across the
    rot/pbrot/seq/port suites).

  ### Workspace layout (1.33)

  Rebuilt to the owner's wireframe (`Imp_tool_layout.pdf`, 2026-09-06):

  - **Left — Imposition controls**, a sticky accordion: General (product,
    finished size, sheet size, duplexed, name, quantity, order #) · Layout
    (position offset, gutter, piece pattern, orientation, flip edge, back
    rotation, efficient mode, best-fit, then the manual grid / per-gap gutters
    / creep / signature panel) · Product (multi-page mode, perfect-bound
    parts + spine + leaves order + cover drop, back file, gang combo — only
    when the product has any) · Bleed (bleed, add-bleed, scale, pull-off,
    smart, streak, per-page) · Specialty (below) · Markings (crop marks, fold
    guides, slug). Sections unmount when collapsed; every setting lives in
    App state, so nothing is lost. "all" / "none" open or close the lot.
  - **Right, top — job strip**: in wp-admin the order queue (collapsible,
    scrolls inside 260px) and the loaded-order line; always the artwork drop
    zone, with the cover/back drop beside it when the product wants one, and
    the approval / active-content notices under them.
  - **Viewport toolbar**: Fit 2 (two sheets across the strip, the default) ·
    − / + · 100% (96 px per inch) · Rulers; Cover/Guts tabs when the output
    has two parts; the parity badge and a one-line sheet summary; Download
    and Send-to-Drive for the part on screen.
  - **Sheets viewport**: every side of the active part in one horizontal
    strip, each with inch rulers on both axes. Sides are rasterised by pdf.js
    only as they scroll into view (a 40-side job must not render 40 canvases
    up front); placeholders are pre-sized from the page box so the scrollbar
    is honest before anything renders. With no output yet the strip shows the
    live layout schematic at the same zoom.
  - **Job report** (collapsible, opens itself when there are notes): layout
    figures, warnings and side reports, per part.

  Two deliberate departures from the wireframe: rulers are drawn per sheet
  rather than as one fixed pair (alignment is then trivial and every sheet
  carries them), and there is a sixth **Product** section, because the
  saddle / perfect-bound / multi-page / gang-combo controls had no home in
  the five drawn.

  ### Specialty settings (1.33)

  Both run in the `imposePdf` wrapper around `imposeCore`, so every product
  path gets them once. (`imposePerfectBound`'s halves call `imposeCore`
  directly — calling the wrapper ran both passes twice, caught by the test:
  two yellow slipsheets and a note printed twice.)

  **Force greyscale print on pages** — `spec.greyPages`, e.g. `"3, 5-8"`,
  numbering the **source** artwork's pages. Vector recolouring would mean
  rewriting every colour operator, colour space, shading and image the page
  reaches, so each listed page is instead rasterised by pdf.js at 300 DPI
  (capped at 40 MP), converted to luminance and re-embedded as a single
  **DeviceGray** image that exactly fills the original MediaBox. DeviceGray
  separates to the K plate only — "exports as CMYK greyscale" on the RIP.
  Boxes and `/Rotate` are untouched, annotations dropped (their appearances
  are in the raster), and the warning says plainly that those pages are no
  longer vector. For perfect bound the numbers refer to the reading-order
  file, so page 2 lands in the cover half as the inside front.

  **Insert slipsheet** — `spec.slip = { on, when: "before"|"after",
  sheets: "1, 5, 10-12", design: "C"|"M"|"Y"|"K"|"custom", customBytes }`.
  Sheet numbers are the **physical sheets of the imposed output** (on a
  duplex job sheet 1 = output pages 1–2). A slipsheet is one physical sheet:
  one page on simplex, two on duplex with the design on both faces. Solids
  are one `DeviceCMYK` rectangle so they separate cleanly; a custom upload
  is sanitised, embedded and fitted to the sheet (page 1 front, page 2 back
  when present). Sheets are inserted highest-first so earlier indices stay
  valid; page labels are spliced to match, so the viewport captions read
  `SLIPSHEET FRONT — SOLID K (before sheet 1)`. Numbers that do not exist
  are reported, never guessed. Slipsheets are not counted in the run
  figures.

  Verified: DeviceGray XObjects on exactly the listed pages and none other;
  solid K/C/Y sheets at the requested positions, both faces; the regression,
  PB and PB-part suites unchanged with both features off.

  ### Leaves onto the sheet — the guts' own arrangement (1.32)

  Closing the `multiMode` leak in 1.31 removed the only way to step-and-repeat
  a book block, and the guts-only card text still pointed at the select that
  was gone. Perfect bound now has its own control, `spec.pbGutsOrder`, in the
  **Perfect bound** card — shown whenever the guts are being produced — with
  the same three arrangements saddle offers its signatures, applied to leaves
  (each leaf a front/back pair; pagination into leaves is identical in all
  three):

  | `pbGutsOrder` | What lands in each cell | Run |
  |---|---|---|
  | `gang` (default) | consecutive leaves side by side — 4-up carries 1,3,5,7 front / 2,4,6,8 back | one sheet = one book's worth; qty = books |
  | `repeat` | every cell the SAME leaf; one form per leaf | divides by cell count (step and repeat) |
  | `cutstack` | the leaf list runs down the piles — 18 leaves 4-up: 1\|6\|11\|16 on sheet 1 | one cut and a drop leaves the block in order |

  `pbGutsMode()` maps these onto the flat pipeline's collation modes
  (`gang` / `each` / `stack`); the operator never sees those names, and the
  flats' `multiMode` still cannot reach the guts. The guts part label names
  the arrangement. Verified: 40-page block 4-up → 10 sheet sides ganged, **40**
  step-and-repeat (20 leaves × 2 sides), 10 cut-and-stack; a spec carrying the
  old `multiMode:"repeat"` leak still gangs.

- **Seam hairline on synthesized bleed** (1.26). The mirrored/streaked band and
  the placed art ABUTTED exactly on the trim edge. Two abutting fills each
  antialias at the shared boundary, so neither covers those pixels fully and
  the white underneath leaks through as a hairline sitting **right on the cut
  line** — the worst possible place for one, since any outward drift of the
  guillotine exposes it. Measured at 600 DPI on the Chandler cover: solid
  `(22,73,156)` lifting to `(108,141,193)` across ~0.005″, on all four edges.
  `scale` was immune, which is the tell: it enlarges one continuous placement,
  so there is no seam to leak through.

  Fixed by overlapping the band across the edge by `SEAM` (0.004″) **and moving
  the mirror axis inward by the same amount**, so the overlap paints the art's
  own content rather than the blank ring — mirroring about `eL+SEAM` maps
  `x=eL` to `eL+2·SEAM`, a few thousandths inside the art, where mirroring about
  `eL` mapped it to white. Only the outermost 0.004″ of art goes unrepresented
  in the bleed, far below any cutting tolerance.

  Verified: hairline lift on the four cut edges drops from **+31/+42/+64/+107
  to +0.3…+0.7** (noise). At 300 DPI the affected fixtures are pixel-identical
  with identical ink coverage — the change is purely sub-pixel seam geometry —
  and the ten core regression cases are byte-identical.

- **A bleed allowance is not bleed** (1.25). `hasBleed` was purely geometric —
  the page is bigger than the trim — and said nothing about whether that region
  contains ink. A designer very commonly sets the document up at trim+bleed and
  then draws the art only to the trim, which produced a page the tool called
  *"treated as bleed-inclusive"* and then said nothing more about. Worse, the
  synthesizer **refused to fire** on such a file (`hasBleed` was true), so the
  operator had no way to fix it either.

  `detectBleedInk()` now rasterizes the band between trim and page edge at
  72 DPI and measures ink per edge. An empty ring (<1% inked) is reported
  outright, and — critically — `art.ownBleed` is set to **0**, because the
  geometric allowance was reporting coverage the art does not have: `covX/covY`
  came out at the full bleed, the fill band computed to `bleed − cov = 0`, and
  the synth drew nothing while still logging *"bleed synthesized"*. Byte-identical
  output with a success message is the worst possible failure here.

  Cost is contained: the probe runs on every page when synthesis is on, and on
  **page 1 only** otherwise — enough to warn, since building at bleed size and
  not extending the art is a document-wide authoring mistake, not a per-page one.

  Found on the Chandler Center booklet (2026-09-02): 8.25″ pages, 8.0″ of art,
  a perfectly empty 0.125″ ring, and a cover designed to bleed on all four
  sides — orange bar, full-width photograph, cream ground, every one of them
  stopping dead at the cut line. Verified: with `addBleed:"auto"` the band
  outside the cut goes from **0% to 100% inked**; a genuine bleed file
  (`cpn_2x4.pdf`) is not flagged and its output is unchanged; **52 regression
  cases across seven suites byte-identical**.

- **Page orientation is part of a saddle spec** (1.21). Saddle stitch folds on
  the **height** edge, so `5.5×8.5` and `8.5×5.5` are different products — not
  one size typed two ways. The two size boxes are read as **width × height**
  for saddle and **long × short** for every other calc, and the trim measured
  when a file is dropped was stored already normalised to long/short. So the
  ordinary operator sequence — *drop the file, then choose the product* —
  left `8.5 × 5.5` in the boxes, and switching to Saddle stitch reinterpreted
  that as a landscape page. The result was a landscape signature: layout
  `1 × 2` instead of `2 × 1 rotated`, cell `17 × 5.5` instead of `8.5 × 11`,
  and every page turned 90° into it. **Nothing warned**, because the drop-time
  conflict check compares long/short and a swapped pair is identical.

  Three fixes, because the trap has three doors:

  1. The trim measured at drop is kept in the **file's own orientation**
     (`detTrim`) and re-applied on every calc change — width × height for
     saddle, long × short otherwise. Drop-then-choose now lands correctly.
  2. The drop-time check flags an **orientation flip** separately from a size
     mismatch, so the order-queue path (where the spec is authoritative and
     nothing is auto-set) says so instead of staying silent.
  3. `imposeSaddle` **refuses outright** when the artwork's page orientation
     contradicts the spec, naming both sizes and the numbers to enter. This is
     the backstop that covers every entry path, including wp-admin.

  Verified by driving the real UI in the operator's sequence: on 1.20, drop →
  `8.5 × 5.5`, switch to saddle → still `8.5 × 5.5`, layout `1 × 2`. On 1.21,
  the switch re-orients to `5.5 × 8.5` and the layout is `2 × 1 rotated`. The
  ten-case regression is byte-identical to 1.20 and registration passes in
  every signature mode.

- **Signatures onto the sheet** (saddle, `spec.sigOrder`) — a three-way radio
  in the options panel. Step and repeat here operates on a signature that
  already carries its own imposition (the 4-page saddle spread: `36|1` on the
  front, `2|35` on the back), so this stage is **imposing an imposition**.
  Pagination into signatures is identical in all three; only which signature
  lands in which cell changes:

  - **`repeat` — Step and repeat (default).** Every cell is the SAME signature,
    stepped across the sheet: one form per signature, and the run divides by the
    cell count (`ceil(qty/C)` sheets per form). Cut, then collate the lifts into
    books. This is the behaviour every build before 1.18 had, and 1.19 restored
    it — the content streams are byte-identical to the pre-1.18 output; only the
    PDF Title metadata differs. `spec.sigRepeat` additionally sets the copy
    count as a **number** ("3× per sheet") and lets the tool pick the
    arrangement, promoting to 13×27.5 or the forced parent when the standard
    sheet cannot hold a whole grid.
  - **`cutstack` — Cut and stack.** The signature list runs DOWN the columns:
    9 signatures 2-up gives `1|6, 2|7, 3|8, 4|9, 5|·`. Cut the pile once, drop
    each lift under the one to its left, and the stack is already in signature
    order.
  - **`gang` — Gang in order.** Consecutive signatures side by side —
    `1+2, 3+4, 5+6, 7+8, 9` — so one sheet through the press is one book's
    worth. A 16pp 3.5×5.5 book (4-up) lands on a single sheet front and back.

  **1.18 briefly made `gang` the default. That was wrong** — it was inferred
  from a report that the step-and-repeat toggle "did nothing", when the real
  cause was that the default already *was* step and repeat, so the toggle had
  nothing to change. The fix was to make the choice explicit, not to move the
  default. If a future session reads a complaint about this control, check
  which mode is selected before changing any default.

  Shared behaviour: uneven cases leave the last form's spare cells **blank**
  (filling them would print unequal quantities of a signature) and the warning
  quantifies the cost; the reverse case — fewer signatures than cells, cells
  dividing evenly among them — tiles instead (2 signatures in 4 cells →
  `1,2,1,2`). Labels and the slug read `FORM f/F SIGS 1+2 OUTSIDE`, and a
  preflight counts every page across the forms and refuses if any is placed
  more or fewer times than the mode calls for.

  Verified against a real 36pp customer job (`AH216627`, 5.5×8.5, 9 signatures)
  with every page stamped — repeat `1|36, 1|36`; cut-and-stack `1|36, 11|26`;
  gang `1|36, 3|34` — and **every half-page backs the correct leaf-mate under a
  single rigid sheet flip** in all three modes, on both flip edges, with and
  without creep. Flats and stickers are byte-identical across the change.

- **Manual grid** (flats & stickers, Fiery-style): the operator can set the
  **columns × rows outright** instead of taking the count derived from the
  priced imp — a 2×4 coupon can be run 9 across × 3 down, 8×2, 4×5, whatever
  the job calls for. A **press-sheet** selector (Auto / 13×19 / 13×27.5 /
  12×18) sits beside it; Auto tries the calc's normal sheet first and only
  promotes to the oversize sheet when the grid won't fit. Orientation follows
  the existing grid-orientation override, else whichever way fits (unrotated
  preferred), and the gutter ladder (2×bleed → bleed → butt) squeezes as
  needed to honour the requested count — reported when it does.
  **Pricing parity is deliberately not assumed here**: the layout is tagged
  `manualGrid`, the badge reads `MANUAL GRID a×b — PRICED n-UP` (amber when
  the counts differ), a warning spells out that sheet count and cost per piece
  will differ, and the slug carries `MANUAL GRID axb (priced n-up)`. It is
  excluded from the parity preflight for that reason — this is the one path
  where placing ≠ priced is intentional rather than a fault. A grid that
  cannot physically fit is refused with its footprint vs the sheet, and
  `MANUAL_GRID_MAX` (400 cells) backstops a fat-fingered entry.
- **Per-gap gutters everywhere**: the same per-gap editor now serves flats and
  stickers as well as saddle — one field per column gap and per row gap, sized
  to the live grid, honoured exactly (verified to 4 decimal places), with the
  full-sheet-fill toggle alongside. Gap arrays left over from a different grid
  are ignored in favour of the uniform gutter and the operator is told. A
  footprint larger than the physical sheet is refused; one larger than the
  imageable area warns unless "fill full sheet" is ticked.
- **Saddle signature gutters** (manual, Fiery-style): the gutter between
  signature copies is editable **per gap on both axes** from a "Signature
  gutters" panel — one field per column gap and per row gap, sized to the
  live `across×down` grid. A **"fill full sheet"** toggle lets the operator
  place gutters that push the layout past the 18.5×12.5 imageable area onto
  the full 13×19 sheet (for guillotine cutting); a footprint that exceeds the
  physical sheet is refused. Internally `buildCells`/`blockOrigin` use
  `colGaps[]`/`rowGaps[]` arrays — uniform gaps are byte-identical to the
  prior fixed-stride output (pixel-verified), and the physical duplex
  simulator confirms registration on both flip edges with asymmetric gutters.
  (An automatic small-book default ruleset is planned but not yet wired —
  gutters are operator-set for now.)
- **Piece patterns** (flats & stickers): Straight / **Head-to-head** (row
  pairs, heads meeting at the shared cut) / **Foot-to-foot** (phase-shifted
  complement) / **Reversal** (alternate columns 180°) / **Reversal
  alternate** (checkerboard) / **Manual** — a per-cell tap-to-flip grid for
  operator judgement calls (dutch-cut prep, grain, ink balance). Each
  piece's back inherits its front's 180° automatically, so patterned sheets
  still register through the duplex flip (simulator-verified per cell). A
  separate **grid orientation** override forces the pieces unrotated /
  rotated 90° on the sheet (refusing through the standard mismatch flow if
  the priced count no longer fits). Patterns don't apply to saddle
  signatures — the spine dictates orientation.
- **Size autodetect**: on file drop the trim is read from the PDF — an
  embedded TrimBox wins; otherwise the media size is judged bleed-inclusive
  when `media − 2×bleed` lands on a rounder size (halves beat quarters),
  honouring `/Rotate`. Standalone drops auto-fill the trim fields; when an
  order is loaded, the order spec stays authoritative and a measurement
  conflict is flagged loudly instead.
- **Bleed override** (default 0.125″/side): flows through everything bleed
  touches — cell clip allowances, art-location heuristics, crop-mark
  offsets, the bleed-clip warnings, and the auto gutter ladder (2×bleed →
  bleed → butt). Non-default bleed is stamped on the slug. Sticker pitch
  stays fixed at 0.25″ per the crack-n-peel spec.
- **Add bleed** (for files that have none): synthesizes bleed for source
  pages that arrive exactly at trim. Four methods — **auto (text-safe)**,
  the recommended default: a true mirror on clean edges, switching to
  streak on any edge where TEXT sits within bleed+0.04″ of the trim
  (pdf.js `getTextContent` gives exact glyph geometry; a mirror there
  would reflect a READABLE copy of the text into the bleed — streak
  smears it into nothing). **Mirror edges** (classic prepress mirror
  bleed: the art's edge content is reflected outward past the trim line,
  all vector, content at the cut stays put). **Scale up** (art enlarged
  just enough to cover the bleed box; trim-line content shifts outward
  and the safety margin shrinks by the bleed amount — the better pick for
  photo collages and faces, where a mirror would visibly reflect people
  at the edges). **Streak** (the outermost sliver of art stretched
  outward to fill the bleed — sliver width adjustable via the "Streak
  sampler" input, default 0.025″, clamped 0.005–0.25″: smaller = purer
  edge color, larger = softer smear — continuous at the cut, nothing readable
  survives; what auto uses on text edges, selectable outright). Per-axis
  the transform is one family: a mirrored map about the trim edge with
  stretch factor k (k=1 = mirror, k=bleed/0.025 = streak); corners
  compose the two adjacent edges' factors, so mixed mirror/streak
  corners stay continuous with both bands. If text detection fails, auto
  streaks every edge rather than risk duplicating text. Applies per page
  and ONLY to pages that genuinely lack bleed — pages with a real
  TrimBox/bleed are never touched. Works across flats, collated modes,
  patterns (mirror strips inherit per-cell 180°), duplex backs, and
  saddle signatures (the spine's no-bleed clip also clips the synthesized
  bleed, so nothing crosses the fold). Interior butt cuts stay clean —
  the cell clip that blocks real bleed blocks the synthetic kind too. The
  UI highlights the control whenever a no-bleed warning fires. Verified
  by pixel tests: true mirror symmetry at every trim edge on both sides,
  zero pixel change inside trim, and zero change to files that already
  have bleed.
- **Smart edge detect** (on by default with add-bleed): each no-bleed
  page is rasterized (pdf.js, 144 dpi) and the actual ink is measured
  against the trim on every edge. Three outcomes per page:
  - ink reaches trim → synthesize normally;
  - ink stops **just short** of trim (≤3/16″ — a full-bleed design that
    fell shy) → the art is pre-scaled about its center so ink reaches the
    cut first (mirror: ×h/(h−gap); scale folds the gap into its factor:
    ×(h+b)/(h−gap)) — without this, mirroring/scaling from the page edge
    would DOUBLE the white sliver at the cut;
  - edges are **white by design** (all margins >3/16″: text pages,
    bordered layouts) → the shy-art **pre-scale is suppressed**, but the
    fill still runs. It used to skip synthesis entirely, which read to the
    operator as *"the bleed control does nothing"* on exactly the files
    where they had reached for it. Mirroring a white edge yields white
    bleed — correct either way — so there was never cause to veto an
    explicit setting; the note now says the fill is white because of the
    file, not the setting.
  Detection failures fall back to synthesizing from the page edge with a
  warning. Verified: shy-art fixtures show ink through the cut with smart
  on and a white sliver with it off; design-margin pages render
  pixel-identical to add-bleed-off.
- **Per-page add-bleed override**: for multipage files a per-page picker
  (blank = job setting / off / mirror / scale) lets e.g. a booklet's
  photo-collage pages use scale while others mirror or stay off. Engine:
  `spec.addBleedPages = {pageNumber: mode}` (1-based, main file; a
  separate back file uses the job-level mode). Overrides reset when a new
  file is loaded. Saddle warnings summarize the per-page outcome
  ("synthesized on 5 of 8 pages…"). Verified by reference-run comparison:
  the per-page run's cells are pixel-identical to all-mirror/all-scale
  runs cell-by-cell per the chosen mode.
- **Gang combo (multiple files on one sheet)**: add 2+ same-trim PDFs in
  the "Gang combo" list and each design takes a share of the sheet's
  cells — blank slot counts split the cells evenly, or set an explicit
  count per file (total may not exceed the cell count; unassigned cells
  stay blank). Pieces fill contiguous blocks in reading order so each
  design cuts as a cluster. 2-sided reads each file's page 1 (front) +
  page 2 (back), and every piece's back registers on its front's
  mirrored cell — color-fixture verified per cell. Qty = press sheets
  (each sheet yields the listed count per design). Job-level add-bleed
  applies per file (per-page overrides are hidden while ganging).
  Flats/stickers only — a saddle booklet is one document. The engine
  accepts the list as `imposePdf(art, back, spec, gangFiles)` with
  `[{bytes, name, slots}]`.
- **Multipage collated flats**: when a flat/sticker file has more pages than
  a single design uses, a "Multi-page file" select offers three handlings —
  **repeat single design** (page 1 [+2], default), **gang in order** (pages
  fill the cells sheet by sheet in reading order), or **cut & stack** (pages
  dealt pile-by-pile so the cut piles, stacked in reading order, yield the
  collated sequence), or **repeat each page** (every piece gets its own full
  step-and-repeat sheet — for per-design run quantities; sheets = pieces ×
  ceil(qty ÷ imp)). 2-sided collated files read front/back interleaved
  (p1 = front of piece 1, p2 = its back, …) or take a separate back file
  (page i backs piece i). Leftover cells stay deterministically blank;
  qty means copies per collated set; sheets = qty × sheets-per-set.
- Sheets = ceil(qty ÷ imp), shown in UI and slug.
- **Marks live INSIDE the printable image area** (12.5×18.5 / 12.5×27 /
  11.5×17.5) — the press can't image the sheet margins, so a margin mark
  would never print. Each crop-mark ray extends from just beyond the bleed
  and stops at the printable boundary or the nearest piece's bleed box,
  drawn only "as size allows" (at standard 0.25″ gutter, bleed meets bleed
  between pieces, so interior marks are omitted). The slug line is placed in
  the largest clear band inside the printable area (with the default jog,
  the strip above the block) and omitted with a warning when there's no
  room. Fold guides follow the same rule.

## Security — malicious-PDF defense

Customer-uploaded PDFs are an untrusted input. The tool treats them as such:

- **Threat inspection on load** — every dropped or Drive-pulled PDF is
  walked for the payload classes that live in the document catalog and
  annotations: document/annotation JavaScript, `/OpenAction` and `/AA`
  auto-run actions, `/Launch` actions, `/EmbeddedFiles` attachments,
  AcroForm/XFA form fields, and RichMedia/Screen/Movie/3D annotations. A
  red **ACTIVE CONTENT** badge lists exactly what was found and warns the
  operator not to open the original in a PDF viewer.
- **Imposition is inherently sanitizing** — source pages are re-embedded as
  vector XObjects into a brand-new document; the catalog/annotation
  payloads never carry over. `stripActiveContent()` also deletes those keys
  from the source *before* embedding, so no orphaned payload objects linger
  in the output bytes either. The output preflight re-inspects the finished
  PDF and refuses if any active content somehow survived. (Verified: a
  fixture carrying JS + OpenAction + AA + Launch + embedded EXE + AcroForm
  is fully detected, and both the imposed sheet and the CLEAN copy come back
  with zero threats and zero payload strings in the raw bytes, content
  pixel-identical.)
- **CLEAN 1:1 copy** — a button on any loaded PDF produces
  `CLEAN_<name>.pdf`: the same pages at the same size, vectors intact, with
  all active content stripped — even for files imposition can't or won't
  lay out (any product, any size). In wp-admin it can be filed straight to
  the order's Drive folder (`CLEAN_Order-<id>-i<item>_…`). **Operational
  rule: staff open the CLEAN copy, not the customer original.** Caveat:
  annotations/form fields lose their visible appearance in a CLEAN copy
  (they're part of the stripped layer).
- **Upload hardening** (`pps-calculators.php`) — the customer artwork
  endpoint validates magic bytes against the claimed extension (blocks
  polyglots/renamed executables), drops an `.htaccess` + `index.html` guard
  in the artwork tree (no execution, no directory listing), and — when
  `wp_options['pps_vt_api_key']` is set — does a **privacy-safe VirusTotal
  HASH lookup** (only the SHA-256 is sent, never the file); ≥2 engine
  detections reject the upload, everything else fails open (second opinion,
  not primary defense). The imposition upload endpoint accepts only
  `IMPOSED_*`/`CLEAN_*` `.pdf` names with a `%PDF` magic check.

Not covered: the press RIP rasterizes and never executes PDF actions, so it
isn't a target here. The larger surface is the WordPress admin itself
(2FA/login throttling) — out of scope for this tool.

## Known pricing/production mismatch (custom long-narrow flats)

The calculators' `across` threshold (`r1 < 3 → 2-up`) prices 2-across for
pieces up to 12.5″ long, but two of anything over 9.25″ can't physically sit
across an 18.5″ usable axis. For **custom** sizes with long edge ≈ 9.5–12.5″
and small short edge (e.g. 11×6 prices 4-up; only 3 fit), the priced imp is
unachievable. Standard presets are unaffected.

The tool **refuses** these by default with a clear error. The operator can
tick **"allow best physical fit"** to place the maximum that fits — the sheet
then carries a red MISMATCH badge in the UI and `MISMATCH n-up placed vs
m-up priced` in the slug. Long-term fix belongs on the pricing side — see
`docs/MASTER_PRICING_LOGIC.md` before touching those thresholds.

## Saddle stitch booklets (printer-spread signatures)

Select **Saddle Stitch Booklet** (or load a saddle order from the queue) and
drop a multi-page PDF in reading order (cover = page 1). The engine:

- pads the page count to a multiple of 4 (blanks at the back, warned);
- paginates classic saddle signatures — sheet *k* carries pages
  `[P−2k | 2k+1]` outside and `[2k+2 | P−2k−1]` inside; folded and nested
  they read in order, outermost sheet = cover (slug-labelled `COVER` so it
  can run on cover stock);
- lays out **impHalf spreads per sheet side** where imp comes from the
  saddle preset table — **injected live from `pps_get_config()['size_presets']`
  in wp-admin** (an admin preset edit can never drift production from
  pricing; the embedded copy is only the standalone fallback) — with the
  verbatim `calcCustomImp` port for custom sizes. The `imp:1` presets
  (12×12, 11×8.5 L, 12×9 L) move to the 13×27.5 sheet at 1 spread/side, as
  `resolveSize`'s signature limits imply;
- gives the spine **no bleed** (pages meet exactly at the fold; dashed fold
  guides drawn in the margins) while outer edges keep full bleed + clip;
- backs up the inside with mirrored slots and automatic tumble: 180° only
  when the press flip axis is perpendicular to the placed pages' head axis.
  **Default flip is short-edge** (Fiery presses feed 13″ sheets short-edge
  first), so horizontal spreads back up upright with no rotation; both flip
  modes are verified with numbered-page fixtures;
- slug shows `SIG k/S OUTSIDE|INSIDE · run N sheets`; total sheets =
  signatures × ceil(books ÷ spreads-per-side).

**No creep compensation in v1** — the tool warns at ≥8 nested sheets; thick
books may need shingling allowance later.

## Scope (v1) and later

- **In:** brochure/flat, postcard, letterhead, greeting card, sticker
  (single-design step-and-repeat, 1- or 2-sided), and **saddle stitch
  booklets** (printer-spread signatures, above).
- **Out (v2 candidates):** perfect-bound & coupon book imposition; creep
  compensation; ganging multiple orders on one sheet; fully hands-off
  automation (a scheduled Claude session or Make.com flow could drive the
  same Drive-in/Drive-out loop server-side; the engine is deliberately
  callable headlessly via `window.__ppsImpose`).

## Deployment

1. Merge to `pps-pricing-config` (Pages serves the standalone tool from the
   branch root — `.nojekyll` already handles the Babel/Liquid issue).
2. Deploy `imposition-tool.html` and `pps-imposition.php` into the live
   plugin directory, pull-based (`pps_plugin_download_url` against a raw URL
   pinned to the commit). The `imposition-vendor/` directory is **not
   deployed by hand** — the plugin creates and fills it on the first load of
   the imposition page, verifying each library against the SHA-256 pinned in
   `pps_impose_vendor_map()`; until a file is present the page uses the CDN
   tag for it. After the first load, `pps_plugin_list_files` should show the
   six files plus `index.html` under `pps-calculators/imposition-vendor/`.
   Bumping a library version = new file in the repo's `imposition-vendor/`,
   new URL in the tool, new hash/size in the map, one commit.
3. Requirements on the site: Drive connected in **PPS Calculators → Google
   Drive**, WooCommerce active. The Imposition submenu appears under PPS
   Calculators for admins (`manage_options`).

### Production state (2026-10-18)

Owner: "push the latest imposition out to the site." Production went from
v1.32 (tool 286,322 bytes, 2026-09-06) and the v1.31 host (28,869 bytes,
2026-09-05) straight to **v1.58** (`imposition-tool.html` 451,423 bytes,
`pps-imposition.php` 38,382 bytes), both pulled from commit `38d9be9`.
Pre-overwrite check: both server sizes matched their repo commits exactly, so
no in-place edit was lost. Staging and production now run the same build.

Found on production during that check, **not in this repo**:
`pps-missive-impose.php` (14,342 bytes, written 2026-10-18 by another
session). It serves the same `imposition-tool.html` from disk inside the
Missive panel with its own order-scoped token, and answers five of the
tool's AJAX actions itself (priority 0) when the URL carries `pps_mpi`. It
does not answer `pps_impose_setups` (1.37) and injects no `maxUpload`
(1.34), so in that frame saved setups fall back to the browser
("saved in this browser only — …") and the upload-size guard is off; the
wp-admin screen is unaffected. The 1.37 host only adds functions, so nothing
that file calls has moved. It still needs to come home to the repo — see
"Server-side patches must come home the same session" in CLAUDE.md.
