# PPS Product Calculators

WordPress/WooCommerce plugin for Priority Print Service — pricing calculators with integrated artwork proofing.

## Operator environment

The repository owner does NOT use Claude Code locally and has no intention of installing it. All work happens through Claude on the web. This means:

- **Never tell the user to "run this from your local machine"** as the resolution to a sandbox issue — they have no local terminal.
- **Never assume they can git fetch, merge, or push locally.** If a push from the sandbox fails (403 etc.), surface the failure and ask the user how to proceed, or suggest using a GitHub PR/web UI instead. Don't hand them a CLI command and call it done.
- **Always do git pushes from this environment.** If a destination branch is blocked by sandbox permissions, that's a real problem to flag, not something to off-load to the user.
- Mirror this expectation in every new chat about this codebase.

## Architecture
- Self-contained React calculators (HTML files with inline Babel)
- PHP plugin handles cart, orders, REST API, SEO, Google Drive, tooltips
- All calculators share: shipping/rush engine, zone map, RichTip tooltips, debug panel, DatePicker
- Logo loaded from PPS_CONFIG.logoUrl (injected by PHP, not embedded)
- Zone map embedded in HTML for standalone testing, overridden by PHP in production

## Files
| File | Purpose |
|------|---------|
| `calc-preview-test.html` | Saddle stitch booklet calculator — most mature, has full proof/preview modals, approval package generation, magnifier, 3D book preview |
| `calc-perfect-bound.html` | Perfect bound booklet calculator — mixed color per-set, perfect binding labor, outfold, perforation, finishing cuts |
| `calc-brochure.html` | Brochure & flat printing calculator — 9 fold types, 3D fold preview (7 proven fold renderers), SheetPreview with front/back upload |
| `calc-coupon-book.html` | Coupon book calculator — registered as the `coupon` calc type in `pps-calculators.php`, has its own FAQ schema slot. |
| `brochure-fold-previewer.html` | Reference: standalone 3D fold previewer tool (vanilla JS, 1453 lines). Source for the proven fold rendering engine now integrated into calc-brochure.html |
| `pps-calculators.php` | WP plugin: cart/orders, SEO schemas (Product/LocalBusiness/FAQ/WebApp/BreadcrumbList), preset routing + virtual-post render, per-preset SEO emission + dedupe filters, sitemap providers (WP/Yoast/RM), noscript fallback, llms.txt with presets section, reorder, edit mode, PPS-Spec/PPS-Production-Start for Missive, per-product defaults, tooltips injection, logo URL |
| `pps-config-admin.php` | Admin config page with tabs: Production, Papers, Finishing, Artwork, Sizes, Shipping, SEO (GBP rating + per-calc-type FAQs) |
| `pps-presets-admin.php` | Admin CRUD for `wp_options['pps_presets']` — list view + edit form. Each preset gets fields (slug, calc, title, desc, image, price_from, currency, defaults JSON) plus collapsible accordions for Tier 1 field overrides, Tier 2 schema-block overrides, Tier 3 extra schema blocks, and per-preset FAQ override. |
| `pps-gdrive.php` | Google Drive OAuth (credentials in wp_options, not source code), artwork upload with idempotent retry, thumbnail generation. **Scopes (2026-10-18):** writes stay `drive.file` (only files the site creates); every (re)connect also asks for `drive.readonly` so the Missive panel can list every file in an order folder, including ones added by hand. The granted scopes are kept in `pps_gdrive_scope` (`pps_gdrive_can_read_all()`); while connected without it, the Google Drive screen offers "Reconnect to list every file" — the old connection keeps uploading until Google grants the new one. |
| `imposition-tool.html` | Browser-based auto-imposition tool (React + pdf-lib): vector-preserving sheetwise step-and-repeat onto press sheets, mirrors calculator pricing imp exactly. Works standalone (drag & drop) or inside wp-admin. See `docs/IMPOSITION_TOOL.md`. |
| `pps-imposition.php` | wp-admin host for the imposition tool (PPS Calculators → Imposition): iframe app + AJAX bridge (order queue w/ parsed spec, Drive artwork proxy-download, imposed-PDF upload back to the order folder via existing Drive OAuth) |
| `pps-paper-report.php` | **PPS Calculators → Paper Report.** Open jobs (processing/on-hold/pending) whose inside, cover or flat stock is not inventoried, with the lead time each carries — paper lives in the line item's `_pps_metadata`, so this is the only place it is queryable. Read-only; cached in `wp_options['pps_paper_report']`, refreshed hourly by cron (`pps_paper_report_refresh`) plus staff-request gap cover. Classification: live config row → the paper snapshot on the order → val tier (<1 inventoried, 1.xx special order, 2.xx factory). |
| `pps-paper-order.php`, `tools-paper-order-test.php` | **PPS Calculators → Paper Order** (owner 2026-10-15): a copy-paste supply order from every open job (processing, on hold), custom orders included. Calculator lines use the yield they were priced on from `_pps_metadata.debug` — flats `pressSheets` (an `imp` under 1 runs 1-up on 13×27.5, so it orders qty sheets of 13×27.5, the calculators' `_physSheets` rule); booklets `parentSheets` inside plus covers at `floor(imp/2)` spreads per sheet (saddle and coupon PRICE covers at `books ÷ imp`, half the paper — noted, not changed); self-cover books have no cover. Custom lines (quotes, pay links, legacy forms) carry free text: the screen guesses paper/size/qty from it (`pps_po_suggest`), the operator confirms once and the plan is saved as `_pps_paper_plan`; a flat plan is imposed with `pps_po_flat_imp` (port of calcBrochureImp), anything else is entered as press sheets. Overs % and parent size (28×40) are settings (`pps_paper_order_settings`); parent yield is straight cuts, both orientations (13×19 → 4, 13×27.5 → 3). "Already printed" (`_pps_paper_done`) leaves a still-open job off without touching its status. Never changes an order. **Emailed every Wednesday 7:00 shop time** (owner 2026-10-17; event `pps_paper_order_weekly`, re-anchored on init if it ever drifts off Wednesday 07:00) to the office, only when there is an open job: the to-order text, stocked papers in use, custom lines still unconfirmed (named, since they are not in the totals), and a link to the screen. `pps_paper_order_last_email` blocks a second send within six days. A test (screen button, or option `pps_paper_order_send_test` = 1, consumed on the next request, result in `pps_paper_order_test_result`) says TEST and is never recorded, so it cannot use up the week. |
| `pps-ship-schedule.php`, `tools-ship-schedule-test.php` | **PPS Calculators → Ship Schedule** (owner 2026-10-16): every open job (processing, on hold) by must-ship date — `mustShipByDate` from the line's `_pps_metadata` (the Job Ticket's "Must ship by"), delivery from `_pps_delivery_date`, rush flagged; custom orders by their "Requested delivery" (must-ship not known). Stored in `wp_options['pps_ship_schedule']` hourly (cron `pps_ship_schedule_refresh`) and on every screen open, so `wp_get_option` answers "what must ship by X" without opening orders one by one. Read-only. |
| `pps-missive-panel.php`, `tools-missive-panel-test.php` | **Missive sidebar panel, READ-ONLY** (owner 2026-10-17: "test it against live tasks without interfering"). A Missive custom iFrame integration loads `/?pps_missive_panel=1&k=<key>`; the page finds order numbers in the open conversation (`#87347`, `order 87347` — never a phone number or a sheet count) and asks `GET /wp-json/pps/v1/missive/panel` (key in `X-PPS-Panel-Key`) for each job's window (production start → must-ship → delivery), Job Ticket, paper (from the Paper Order's own reading, `pps_po_build`), and "run together": open jobs on the same paper AND press sheet whose windows overlap, with combined sheets. No order in view → every open job by ship date. It also shows, greyed, what the planned automation would write (task title with the window, due = must-ship, labels for paper/sheet/RUSH/finishing). The page calls only `Missive.on`, `fetchConversations`, `search`, `openURL`; the server never writes — the test pins both. Key in `pps_missive_panel_key` (made on first visit to PPS Calculators → Missive Panel, which shows the URL to paste; regenerating cuts off the old link). Open jobs cached 5 min in the `pps_missive_panel_open` transient. Missive's task API takes `due_at` but not a start date, so the window lives here and in the task title. **Subtasks + board (2026-10-18, owner: "Base it on subtasks. The panel should show the board with sortable job attributes").** The board always shows: sort by must-ship, start, delivery, paper, sheet, sheets, qty, task state, task due, date mismatch, order, customer; group by paper+sheet, sheet, task state, finishing, ship date, rush; text filter; hide printed/done (prefs in the iframe's localStorage). Each job is paired with its Missive SUBTASK through the order conversation: the owner's API token (`pps_missive_api_token`, autoload off, pasted on the Missive Panel screen, never sent to a browser; Bearer to `https://public.missiveapp.com/v1/`, needs Missive's Productive plan) reads open + recently closed subtasks (`type=task`, 2-min transient `pps_missive_tasks`); conversation → order in `pps_missive_conv_orders` from what the panel saw, an order number in the task title, or the conversation subject (≤8 lookups a refresh; none = 0). A subtask due on another day than the job's START date is flagged (the team sets task due = start: 12 of 16 live on 2026-10-18). Start / Done / Reopen PATCH only `{"tasks":{"state":…}}`, only for a subtask the panel LISTS (`pps_mp_task_listed()`: any task in its own task list that sits in a conversation — paired job/order subtasks AND Missive-only rows; since 2026-10-25, owner: "the top box has the correct button but the lower tasks don't" — the board's Missive-only rows were refused as unpaired and led with a plain "due …" header; now they lead with the same clickable pill, red when overdue), only when "Let the panel change subtask state" (`pps_missive_allow_state`) is ticked — off by default. **The due date is an editable pill (2026-10-24, owner: "the pill on the subtask with the due date should be editable and should change the task due date in missive")**: with that same switch on, the pill shows date AND time ("due Mon, Oct 26 at 5pm", `due_time` = `pps_mp_unix_hm()` of `due_at` in shop time) and IS the control (2026-10-24, owner: "Clicking the due date pill is the change button - not a separate button. You can just use the 4pm 5pm 7pm presets"): clicking it puts a date field and 4pm / 5pm / 7pm chips (`PPS_MP_DUE_TIMES`, the current time chosen, else 5pm) in its place; Save → `POST /missive/task-state` `{task, due, time}` → `pps_mp_set_due()`, same listed-subtask rule, any other time refused, PATCHes only `{"tasks":{"due_at":<unix>}}` at that shop time and **counts it saved only when Missive shows that due date** (2026-10-25, owner: "Ensure that the due date changes are also changing the task within missive in all circumstances"): the PATCH's answer (`pps_mp_due_of()`), else a fresh `GET /v1/tasks/:id`; on a mismatch it is sent once more and read again, and a task still showing another date is an error naming that date ("Missive did not take the new due date — the task still shows …"); a subtask missing from the 2-minute list is looked up directly (still subtasks only); every Missive refusal carries Missive's own reason (`pps_mp_api()`); the open conversation's ORDER-LEVEL subtask (the AI one most orders carry) sits in the "Subtasks in this conversation" box with its state, Start/Done and the same editable due pill (Missive's docs: PATCH /v1/tasks/:id takes title, description, state, assignees, team, due_at; due_at a Unix timestamp); off, the pill is plain. **Creating one subtask per job (2026-10-18, owner: "create the tasks - one task per line item - in missive").** A "Create N subtasks — one per job" button on the order card, only inside that order's own conversation (the site accepts only a conversation it has seen holding that order), only when "Let the panel create subtasks" (`pps_missive_allow_create`, off by default) is ticked. `POST /v1/tasks` with `subtask: true`, `conversation`, title `#87347 · job · qty × size · start … · ship … · deliver … (job n of m)` (delivery added 2026-10-22, owner: "include start, ship, and delivery dates in the title"; subtasks made before keep their old title; the greyed preview title carries it too), the Job Ticket as description, due on the START date at 17:00 shop time; no assignees, nothing moved to an inbox. Created ids live in `pps_missive_item_tasks` (item → task, saved after each, so a failure part-way never duplicates and a job never gets a second one); the board pairs such a subtask with its job alone, ahead of the order-level (AI) one. Panel layout (2026-10-18): a filter bar that stays at the top (status chips All / To do / In progress / Done / No subtask with counts, "subtasks only" ON by default (owner 2026-10-18; ignored when the No subtask chip is chosen), sort, group, ship-date window, paper, add-ons (2026-10-19, owner: "add the option to filter Add-ons as well": any / with add-ons / none, every job with a kind — "Any Coating" — or one exact choice — "UV Gloss (both sides)", from each row's `addons`; `addonOk()`), search, rush only, late start (2026-10-19, owner: "late being behind start date": start date before today, not marked printed, subtask still to do or none — `lateStart()`; a count beside the tick and "LATE START" on the row), hide printed/done, reset), the open order folded into a collapsible card, **job specs as coloured pills** (2026-10-19, owner: "rather than viewing a dry list of job attributes, lets make them pills with unique colors": paper · sheet · sheets, print, pages, qty, size, each add-on as chosen, rush, start date. **One fixed colour per KIND (2026-10-22, owner: "A consistent pill for paper, another for print specs, another for the page count, etc. RED with white font should be reserved for unusual things (non inventoried paper, add-ons enabled, rush shipping)")**: classes `k-paper`, `k-print` (flats "Color 2-sided" / "Color / B&W"; booklets "Inside … · Cover …" or "…, self-cover" — `pps_mp_print_spec()`, the keys PPS-Spec reads), `k-pages` (booklets only, "16 pp"), `k-qty`, `k-size`; `pill-flag` (DARK red `#7f1d1d`, white text — owner 2026-10-22: "other factors be dark red with white text") only for a paper not in stock ("· NOT STOCKED", from the Paper Order's `in_stock`), each add-on, and RUSH; LATE START (`pill-late`) keeps the brighter red `#c62828` with white text; one builder, `specPills()`, draws them for board rows AND for the open conversation's jobs — **"Subtasks in this conversation" is the first card in the open order's card** (2026-10-22, owner: "the subtask(s) in the open conversation should appear with these attribute color-coding elements at the top of the sidebar"; `subtaskStrip()`): each job's own subtask title and state (or "No subtask"), then its pills; an order-level subtask named beneath; start date plain; the classes are `pill`, `pill-plain`, `pill-late` — NEVER `.alert`, which Missive's own missive.css makes a full-screen fixed overlay, as the first draft found; `tools-missive-panel-page.mjs` runs the board inside a stand-in Missive frame with that rule loaded), **Missive-only rows (2026-10-20, owner: "tasks on missive's calendar that should be appearing in our integration but are not. Is it capping the view by current week?")**: nothing capped by week — the date filter defaults to any, but whatever was chosen is remembered in the browser, so the count line now names every filter narrowing the board ("N hidden by: ships within 7 days, …", red when a date filter is on). The real gap: the board was built only from OPEN WooCommerce jobs, so an open subtask whose order is completed/pending/cancelled/not on the site, whose conversation names no order, or a second subtask on an order, was only counted. `pps_mp_extra_rows()` makes each open (to do / in progress) subtask no board row carries its own row (`missive_only`, dated by the task's due date, the reason said, [Find in Missive]), shown by default with a "Missive-only tasks (N)" tick (`PREF.mOnly`); at most 40 order lookups a refresh. the Analytics button (see `pps-analytics.php`), and a build stamp (md5 of the file) at the foot so the version Missive is running can be read off. **Google Drive (2026-10-18, owner: "an integration that opens google drive to the order in question")**: the order card has a Drive box (Open folder → `_pps_gdrive_folder_id`, and every file in it via the imposition tool's read-only `pps_impose_drive_list`, imposed files first, each opening in Drive — every file once Drive is reconnected with `drive.readonly`; until then only the files the SITE created, and the panel says so), and each board row a [Drive] link; no folder says why (no artwork / still uploading / upload gave up). Links only — the panel never downloads a file, and Drive's own sign-in decides who can open them. Not automatic yet: creating on a new order needs the order email's Message-ID (Missive's `references`). |
| `pps-missive-impose.php`, `tools-missive-impose-test.php` | **The imposition tool inside the Missive panel** (owner 2026-10-18: "It runs on the site and the iframe pipes it in"). An Impose button on the panel's order card (Drive box) and an [Impose] link on each board row open `/?pps_missive_impose=1&k=<panel key>&order=<id>` in an iframe inside the panel ("Open wide ↗" opens the same page in the browser; Back returns, and new panel data never reloads the tool mid-job). The page is the SAME `imposition-tool.html` the wp-admin screen serves, from disk — the engine is not copied. Missive's frame has no WordPress login, so the page carries an ORDER-SCOPED token (`hash_hmac('sha256', 'pps-impose|<order>', panel key)`) and its calls go to `admin-ajax.php?pps_mpi=<order>`, answered first (priority 0, `wp_ajax_` and `wp_ajax_nopriv_`) for that order only: list = that order's rows, built field for field like pps-imposition.php v1.31's list (the test pins the two field lists equal); download = only a file IN that order's Drive folder (the Drive connection can read the whole Drive since `drive.readonly`); upload = IMPOSED_/CLEAN_ PDF bytes into that folder, with an order note "…filed to Drive from the Missive panel"; setups = the office's shared saved setups (`pps_impose_setups`, v1.37), read and saved through pps-imposition.php's own sanitiser; set_status / set_hidden refused. The page also passes `maxUpload` (v1.34's size guard) and uses v1.58's vendored libraries from `imposition-vendor/` when they are already on the site. A call without `pps_mpi` falls through to pps-imposition.php untouched. Never signs anyone in. **Live imposition is v1.59 (`pps-imposition.php` 40,591 bytes and `imposition-tool.html` 454,464 bytes, both ff116ac on `claude/imposition-tool-google-drive-185wyl`, deployed 2026-10-18 21:40) — not this branch's older copies; the test runs against those two, pulled from git. v1.59 added `files` to each list row (every imposable file in the folder, `pps_impose_folder_files()`, so the operator can pick another than the match); the bridge carries it since 2026-10-19 — downloads were already limited to files IN the order's folder, so any of them can be fetched. When the imposition tool adds an AJAX action or a config key, this bridge needs the same addition or the feature degrades inside Missive (as setups and maxUpload did for six minutes on 2026-10-18).** |
| `pps-missive-ship.php`, `tools-missive-ship-test.php`, `tools-missive-ship-page.mjs` | **Shippo labels inside the Missive panel** (owner 2026-10-18: "lifts the job info from the thread and then we can buy labels for the address, view shipping times, multiple carriers, etc all from within missive"). A Ship button on the panel's order card (with labels already bought and the last tracking number, and — once the order has any label — **Copy tracking (N)** (owner 2026-10-24: "add a copy tracking button once shipping is started"): every tracking link as text to paste to the customer, one line or "Box n:" lines, the number where there is no https link; `pps_ms_summary()['tracks']` holds the panel's own labels plus labels bought in Shippo's web app as far as the CACHED analytics label list (`pps_an_labels`, last 30 days) knows them — refunded left out, no Shippo call; copied through the clipboard API, else a selected textarea, since Missive's frame may not grant the clipboard) and a [Ship] link on each board row open `/?pps_missive_ship=1&k=<panel key>&order=<id>` in the panel's frame (the imposition frame, `FRAME`). The page shows the order's ship-to (shipping address, else billing — said), the earliest must-ship and promised delivery, the calculator's `_pps_est_weight_lb` / `_pps_est_cartons` as boxes (a Shippo parcel template named in the product — "Armadillo" — else the smallest saved box rated for one carton's weight), editable, and a ship date. **Rates**: one Shippo shipment per box, from the ship-from setting (default 2941 W Eastman Dr, Anthem AZ 85086 — what the carrier accounts and estimates use; the WooCommerce store address is Peoria), every ACTIVE carrier account (owner: "Every active account"), each rate naming its account and marking a non-Shippo one (customer-named FedEx/UPS accounts exist), only services every box can use, summed; arrival = ship date + the carrier's business days in transit (`estimated_days`, Mon–Fri), shown as "N business days · arrives <date>"; FedEx's EXPRESS services answer one day short (live quote 2026-10-19: overnight 0, 2Day 1, Express Saver 2 — UPS's matched its services), so for those the service's own promise is used (`pps_ms_transit_days()`: overnight 1, 2Day 2, Express Saver 3); this is not Shippo's dashboard date, which is Shippo's own estimate, on time / late against the promised delivery; routine carrier noise dropped, the rest folded under "Carrier notes"; Shippo's anonymous "missing authorization … reconnect your carrier account" is replaced by the account's name (accounts whose OAuth `object_info.authentication.status` is not authorized are marked `needs_auth`; 2026-10-19: UPS "Cogent Promo" 1F80E2 was active but `authorization_pending`; DEACTIVATED the same day at the owner's request — `active: false` only, settings kept; turn it back on in Shippo → Settings → Carriers after reconnecting with that UPS login). **Buying** is off until PPS Calculators → Missive Shipping → "Let the panel buy labels" (`pps_missive_ship.allow_buy`) — owner: "No caps, just the tick + confirm" — and every purchase is a confirm naming carrier, service, account billed, price and address. The browser names an OPTION of this order's server-side quote (transient `pps_ms_q_<order>`, 30 min, consumed by the purchase so a double press buys once), never a rate id; one transaction per box, attached to the order's Shippo order (the store sync's, found by order number in Shippo's latest 300) as labels bought in Shippo are, each label saved to `_pps_shipments` as it is bought (a failure part-way keeps and says what was bought), a second label only after "this order already has N labels" is confirmed, a private order note. Never changes the order's status, never emails, never voids or refunds (Shippo does those). The page carries an ORDER-SCOPED token (`hash_hmac('sha256','pps-ship|<order>', panel key)`) for `POST /pps/v1/missive/ship/rates` and `/buy` (header `X-PPS-Ship-Token`); the Shippo token (`pcf.shippo_api_token`) never leaves the server. Label and tracking links post `{ppsOpen:url}` to the panel, which opens them with `Missive.openURL` (same-origin, https only). **Return address** (owner 2026-10-19): Shippo's `address_return`, printed on the label and where an undeliverable parcel goes back — `pps_missive_ship.return`, default 8380 W Emile Zola Ave #5224, Peoria AZ 85381 (blank Street falls back to the ship-from); `address_from` stays the ship-from so rates and transit are still from Anthem; whether every carrier prints the return address rather than the sender is unverified until the first label. **Address on the Ship page (2026-10-20, owner: "if I go into shippo and change an order's shipping address, it doesn't transfer to the shipping panel. If I change the shipping address in the missive integration it doesn't preserve it past the screen"; chose mismatch detection, use Shippo's address, save to order).** Shippo cannot tell the site (its sync only reads WooCommerce) and the page's fields only shaped the quote. Now the page asks `POST /pps/v1/missive/ship/address` (same order token) `{check:1}` on load → `pps_st_shippo_status()` (which now also returns Shippo's `addr`); a different place is shown as "Shippo has a different address for this order" with both, and agreement is said as "Shippo's order and this order both have: <address>" (**an address edited on Shippo's DASHBOARD is invisible to its API** — confirmed 2026-10-21 on 87675: the dashboard's Orders → 87675 → Ship to showed New Castle DE 19720-4865 while `GET /orders/<id>` (the only order for that number) still returned San Mateo, unchanged since import, and no shipment or saved address held it; so the check compares the site with Shippo's order RECORD only, and says so; dashboard edits must be made on the site too) (2026-10-20: "matches Shippo" read as an all-clear on 87675, where both still held the old San Mateo address — the New Castle correction had been typed into the Ship page before Save existed and lived only on an unsaved rate quote), and **Use Shippo's address** (confirm) saves it; any edit of the fields shows "Edited here only — not saved to the order" with **Save to the order** (and the saver's name, remembered in the frame's localStorage); buying with an unsaved edit asks first (OK saves, then re-quotes). Both saves go through `pps_st_change()` (`pps_ms_address_call()`), so the order, Job Tickets, the panel's subtasks and the conversation note follow exactly as the order card's Ship to → Change, the held quote is dropped, and the order note says "(Ship page[, from Shippo's address])"; refused when the panel's ship-to switch is off. Nothing is adopted from Shippo without a click. `tools-missive-ship-address-page.mjs` drives it in a browser. Settings in `pps_missive_ship` (ship-from incl. phone — carriers need one; the shop's (623) 267-9479 is the default and was saved on production 2026-10-19, USPS also an email, default Office@ — label format, allow_buy). US addresses only (international needs customs: Shippo). **Many labels, signature, insurance (2026-10-18, owner: "move insurance and signatures options in … purchasing multiple labels for the same address at once … a list of the tracking links").** A box row carries a count ("× 12"), up to `PPS_MS_MAX_BOXES` (30) labels a run; identical boxes are quoted with ONE shipment (fast) and priced per box × count, with the price each shown. A Shippo rate buys one label, so at purchase each further box of a size gets its own shipment — same box, address and extras, `carrier_accounts` = the chosen account only — and must come back as the same service (account|token|terms) within `PPS_MS_DRIFT` (2%) of the quoted price, else the run stops with what was bought kept and said. Signature (`STANDARD`, `ADULT`, `INDIRECT` FedEx, `CERTIFIED` USPS) and insurance (declared value per box, Shippo/XCover, content "Printed materials") ride as the shipment's `extra`, so carriers that cannot do them drop out and the rates INCLUDE them — Shippo's `included_insurance_price` is shown per rate (live check 2026-10-18: UPS Ground $34.80 → $44.69 with signature + $250 insurance, $3.64 of it insurance). Each label records `signature`/`insured`; transactions carry "Order N · box n of m". After a purchase the page lists every tracking link, the same list as text with "Copy tracking links" (to paste to the customer) and "Open all N label PDFs"; the private order note lists every box's tracking number and link. Whether attaching to the Shippo order makes Shippo's store sync mark the WooCommerce order Completed, as buying in Shippo does, is unverified until the first real label. |
| `tools-contract-price-test.mjs`, `tools-contract-price-test.php`, `docs/patches/2026-10-18-saddle-contract-price-list.patch` | **Contract price lists** (owner 2026-10-18: the Armadillo Home Warranty booklet, product 35765, moves off its WCPA form "IH - Armadillo Booklets" (35764) — "keep their price list", "lock it, quantity only"). A product may carry `_pps_contract` meta `{name, lock, prices:{qty:price}}`, edited in the product's **PPS Defaults** tab ("Contract price list": name, `qty = price` lines, Lock the spec). `pps-calculators.php` injects it as `PPS_CONFIG.contract`; the saddle calculator (`_CONTRACT`/`_LOCK`, `ppsContractQty()`) then offers only the listed quantities (a menu showing each price), charges exactly the listed price plus what the customer chooses (proof, artwork edits/design) — NOT the automatic "add bleeds" charge, which has no control and would open every quote above the agreed price — with rush on top as usual (the regular Shipping & Delivery step — address, delivery estimate, date picker — is unchanged; delivery is included), shows the spec as a read-only card (papers in the contract's customer wording when set — `show.inside`/`show.cover`, e.g. "House-provided cardstock" — and NOTHING the customer reads names the stock — not the page, the Job Ticket, the cart/order summary or the copied price table (owner 2026-10-18: "paper should not mention on the front end to the customer what type of paper it is"); the real stock stays in the metadata (Paper Order, Missive panel), in staff-only PPS-Spec, and on a staff-only **Production Paper** item line, `pps_production_paper_line()`, hidden from receipts by `pps_internal_item_meta_keys()`), hides Pages / Printing & Paper / Finishing, and takes nothing about the spec from a link, reorder or cart edit (a link's qty lands on the nearest listed one) — or from the ARTWORK: under a lock the uploader's `onPagesDetected` (a 12-page PDF used to make the job 12 pages, at the 8-page price) and `onSizeOverride` ("Match ordered size to art") are not passed, so a mismatched file is reconciled/flagged like any other and the spec stays. The Job Ticket says "Pricing: <name> price list · qty @ $price"; the metadata carries `contract`. At add to cart `pps_contract_check()` requires the job's own quantity to be listed and the price at least the listed one, and a contract product skips the materials floor. **No proof step (`simpleArt`, owner 2026-10-18, on for Armadillo: "this customer doesn't have varying artwork"):** the contract box's "No proof step" tick; the calculator (`_NOPROOF`) then offers only Upload Art with Order / Email Art After Order / Artwork already discussed, no Proofing menu (proof forced to 0 against defaults, reorders and edits), no approval in the uploader ("Printed as supplied"; "View pages" still opens the pages), and Add to Order does not wait for an approval — the originals go to the order as uploaded, no approval package. Ticket "Proof: None — print as supplied (contract)", metadata `noProof`, server Art status "Uploaded as supplied — no proof on this contract", PPS-Spec proof token `AsSupplied`. **Prices live only in the database — the repo is public.** Without a contract the build quotes exactly what it did (pinned on five jobs). **Saddle only.** The calculators are compiled from JSX on `claude/design-it-online`; this branch carries the compiled mirror, so the source change is kept as the patch — apply it to the saddle source wherever that branch goes next (it applies cleanly to both `2c9878b`, production's `482509f` build, and `5fa8c85`, `f845122`'s). |
| `pps-analytics.php`, `tools-analytics-test.php` | **PPS Calculators → Production Analytics** (owner 2026-10-19: "review what is being accomplished and at what rate. Graphs and charts, as well as fulfilment stats. Include estimated sheets printed as well as estimated cost (paper + color)"). Read-only, window 30/90/180/365 days, cached an hour per window (`pps_analytics_<days>` transient; Refresh rebuilds; the 30- and 90-day windows are rebuilt hourly by cron `pps_analytics_refresh`, so a click normally reads a finished result). Orders processing/on-hold/completed (cancelled, refunded, failed, pending ignored). **Loading (fixed 2026-10-19):** the first version loaded every order from 120 days before the window as objects, all at once — on production that exhausted PHP memory/time and the Missive frame showed WordPress's "critical error"; now `pps_an_order_ids()` asks only for IDS of orders paid (created) in the window, completed in it (`date_completed`), or still open, and `pps_an_orders()` yields them one at a time, emptying the object cache every 100; the frame page catches any error and says it. **Received** = by the week PAID (else created): orders, jobs, revenue (order totals). **Fulfilled** = reached Completed in the week (Shippo completes on label purchase, so the completed date stands in for the ship date); **on time** = completed on/before the order's earliest `mustShipByDate` (orders without one, i.e. custom, are left out of the rate and counted); turnaround = business days paid → completed (median, 90th, histogram); late shipments named with edit links; the open backlog (orders, jobs, sheets, past must-ship, past start date not printed). **Sheets** = press sheets exactly as the Paper Order counts them (`pps_po_calc_rows()` / the saved `_pps_paper_plan`), no overs; a custom line with no plan is not guessed at — counted and named as not counted; `_pps_paper_done` lines still count (they were printed). **Cost** = paper + colour only, the calculators' material model: paper price per sheet from the order's paper snapshot, else the config row with the same label (`papers_nc`/`papers_cs`), plus clicks per printed side at `pcf.printing_black_cost` / `printing_fullcolor_cost` — flat side colour = black + colour, B&W = black; booklet inside black×2 (+ colour×2 unless B&W), cover colour×2 (black×2 when B&W), the shapes of `pps_materials_price_floor()`; a custom line's colour is unknown so it is costed 4/4 and said; a paper with no price anywhere keeps its sheets and clicks and is flagged. No labour, finishing or shipping. Six inline-SVG charts (no outside script, one 440-unit width so the text stays legible in the Missive sidebar): received vs fulfilled, sheets, paper + colour (stacked), revenue, on time vs late, turnaround; tables by product (jobs, revenue, sheets) and sheets by press-sheet size. **Shipping labels bought, per day (2026-10-19, owner: "all shipping labels bought per day with links to the shippo label downloads for that day")**: last 30 days whatever the window, read from Shippo's transaction list (`pps_an_labels()`, `transactions/?object_created_gte=` from midnight shop time), so it holds labels bought in Shippo's web app as well as the panel's; one fold per shop-time day (labels, postage, refunded listed not counted), each label: time, order (its metadata "Order N · box…" or its Shippo order's number), carrier · service and postage (from its RATE — looked up once each and kept in `pps_an_label_rates`, Shippo order numbers in `pps_an_label_orders`, both autoload off, at most `PPS_AN_LABEL_LOOKUPS` (40) new lookups a build, the rest said as still loading), tracking link, and the Shippo label PDF (signed links, about a year); two charts (labels, postage per day); cached 10 min (`pps_an_labels`), rebuilt by the hourly cron; never buys, voids or changes a label. **Every section folded (2026-10-20, owner: "make all headers collapsable which is on by default")**: each card is a `<details class="card" data-sec=…>`, all closed when the page opens (nothing remembered), the tiles stay open above them, Open all / Close all (`pps_an_script()`, the page's one script); the labels fold is the slow one, so it is NOT built with the page — opening it fetches its body once (`data-lazy`: admin `admin-ajax.php?action=pps_an_labels` with the screen's nonce and manage_woocommerce; Missive frame `?pps_missive_analytics=1&k=…&part=labels`), a failed fetch says so and retries on the next open; `tools-analytics-page.mjs` drives it in a browser. **In the Missive panel too (2026-10-19, owner: "add the analytics to the missive panel too")**: a 📊 Analytics button on the board opens `/?pps_missive_analytics=1&k=<panel key>&days=` in the panel's frame (`pps_an_frame_html()`, the same body as the admin screen via `pps_an_output()`); answered only with the panel key, read-only, a rebuild from there at most once a minute (`pps_an_frame_refresh`); order links are handed to the panel (`{ppsOpen:url}`) and opened through Missive. |
| `pps-shipto.php`, `tools-shipto-test.php` | **Changing where an order goes** (owner 2026-10-19: "change order shipping addresses proactively and have that populate across the site, the task, and the shippo integration (both webui and api interface), since one person may change the address and another, days later may do the label purchase"). The WooCommerce order's shipping address is the ONE source; change it on the order screen as always, or from the Missive panel's order card (Ship to box → Change → confirm; `POST /pps/v1/missive/ship-to`, panel key; switch `pps_missive_allow_address`, ON unless unticked on the Missive Panel screen). `woocommerce_update_order` (`pps_st_on_save`) compares the address with the last recorded one (`_pps_shipto_hash` / `_pps_shipto_snapshot`; case, punctuation and ZIP+4 ignored) and, when it moved, `pps_st_propagate()`: each calculator line's `_pps_metadata` (`shipAddr` kept with its other keys, `shipState`, `shipZip`), the "Ship to:" line of its Job Ticket and Order Summary; the Ship page's held quote (`pps_ms_q_<order>`) dropped so no label is bought to the old address (the Ship page reads the order when it opens, so the panel's label purchase — Shippo's API — uses the new one); one private order note (who, from, to, what followed, Shippo, "delivery date not re-quoted — transit may differ"); `_pps_shipto_history` (last 20) and `_pps_shipto_last`. Missive (when the API token is saved): the panel's OWN per-job subtasks (`pps_missive_item_tasks`) get the new Job Ticket as their description (PATCH description only; order-level tasks someone else wrote are not edited), and a note is posted (`POST /v1/posts`, username "PPS site") into every conversation `pps_missive_conv_orders` ties to the order; failures are named in the order note. **Shippo's web app cannot be corrected through its API (orders are create/read only) and its WooCommerce sync re-reads orders on its own schedule**, so the change is CHECKED: the Shippo order's to-address against the new one (`pps_st_shippo_status`: match / stale / none — not imported yet, will read the new one / unknown), said in the note, the Missive note and the panel ("Shippo still shows the OLD address — buy from the panel, or correct it in Shippo before buying there"), with "Check Shippo again". The first save after deploy only records a baseline; open orders got one on admin_init (`pps_shipto_baseline_v1`). Validation: name or company, street, city, two-letter state checked WHOLE (cutting "Arizona" to two letters made AR — found by the test), 5-digit ZIP or ZIP+4 (written with a dash). |
| `pps-finishing-report.php` | **PPS Calculators → Finishing Report.** Open jobs (processing/on-hold) that need a step besides printing — coating, fold, perforation, round corners, bundling, outfold, magnetic backer, die cut, drilling, foil — grouped by step with counts, a word filter ("UV" finds UV Gloss and Spot UV, not aqueous), soonest delivery first, rush flagged. Written for "which orders require UV coating right now" (owner 2026-09-29), which no screen could answer. Reads a calculator line's `addons` (or an older summary's finishing lines only) plus the flats' fold; anything else — a quote's `Specs`, a WCPA option — is scanned as text and marked "from the order text — check it". "Coated" names a paper and never counts as a coating; an option answered None/No/N/A is nothing. Read-only; cached in `wp_options['pps_finishing_report']`, hourly cron `pps_finishing_report_refresh`. `tools-finishing-report-test.php` is the gate. |
| `pps-job-health.php` | **The print file measured on the order, and the exceptions that announce themselves.** At line-item creation (priority 20, after the Job Ticket) it opens the print-ready PDF from the approval package — or the raw PDF when the booklet raw path shipped it — and writes "Print File Check": kind (raster / vector / mixed), pages, sheet size and, for the calculators' own raster files, pixels ÷ inches = effective DPI (the print-ready file is found by its NAME — stored paths are random — and "raster" means exactly one sheet-sized image per page, so a layout PDF is never given a DPI; both were wrong until 2026-09-26 and put a false "62 DPI" note on 87272); under 280 gets `_pps_print_check_warn` and an order note from the order-processed hooks. It cannot see an image that has the right pixel count but was scaled up (87171 measures 300 by count); the two print-DPI test suites cover that before a build ships. **The daily email below was RETIRED on 2026-10-15 (owner) in favour of the Paper Order screen; the event is unscheduled on init and nothing listens for it — `pps_job_health_digest( false )` still builds the text on demand.** Daily cron `pps_job_health_digest` mailed the office (via `pps_reorder_contact_recipient()`, never `orders@`) every open job that needs a person: prepress review, low-res print file, staff proof awaiting, hardcopy proof with no usable address, delivery on a closed day, checkout refusals since the last digest, and customer artwork not on Google Drive two hours after a paid order (judged by outcome, so any failure path shows up), with a disconnected Drive said first. Sends only when non-empty; the last digest is in `wp_options['pps_job_health_last']`. `tools-job-health-test.php` is the gate. |
| `pps-intake.php`, `tools-intake-spam-test.php` | **The site's contact forms** — `[pps_intake form="quote|support|reorder"]` (home page, /contact/) and the category wizard's submissions all go through `pps_intake_record()` / `pps_intake_notify()`. They replaced the Forminator forms in August 2026; the Forminator forms still exist but are on no page, so editing them changes nothing a visitor sees. Spam (2026-10-06): bots put a Russian phishing link in the NAME and a victim's address in EMAIL, and the confirmation's "Hi <name>" mailed the link to the victim under the shop's name. Now the confirmation echoes nothing typed, `pps_intake_spam_reason()` (link in name/phone/order ref, digit run or overlong name, Cyrillic) keeps a submission as a DRAFT with `_pps_q_spam` and mails nobody, and confirmations are capped at 30/hour site-wide. Live at `5fe33c8`. **Rule for every public form: a confirmation sent to a typed address carries nothing the visitor typed** — the audit after (2026-10-06, every public entry point on production, matched to its commit) found the calculators' "Ask a question" echoing name, question, posted label, posted summary and reopen link, and the assistant transcript going to any gate address; both fixed at `5a79643` and gated by `tools-relay-test.php`. The Forminator forms were set to draft (Forminator refuses submissions to an unpublished form). **Form token (2026-10-19)** — the 2026-10-18 run was subscription bombing: 36 quote requests in three hours (87558–87593), made-up names, nonsense one-liners ("My goldfinch loves to play with it."), callback ticked, `+1 (NNN) NNN-NNNN` phones, real-looking Gmail addresses (the victims), rotating IPv6; text a person could write, so the text rules passed it and the office and each victim were mailed. Bots POST to admin-post.php without running the page, so every intake form now carries an empty `pps_tok` that its script (`pps_intake_token_script()`) fills from the uncached `admin-ajax.php?action=pps_intake_token` on the first pointer/touch/key in the form as soon as the form scrolls into view (IntersectionObserver) or on the first pointer/touch/key, or holds the submit until it is in (a failed fetch still submits); both form scripts carry `data-cfasync="false"` because Cloudflare Rocket Loader otherwise defers them past the first click. `pps_intake_token_reason()` (HMAC of the timestamp with AUTH_SALT; at least 2 s after first touch, at most two days old) runs in the handler: no/forged/too-fast/expired → `$values['__spam']` → spam draft with the reason, files not kept, mailed to NOBODY. Never refused — the visitor sees "sent". Pages are cached: after deploying a form change, purge the page cache and confirm the live home page carries `pps_tok`, or real requests from the stale form land as drafts. **Since 2026-10-19 the other two public forms carry it too**: the category wizard's quote request (its script, `data-cfasync="false"` now, fetches the token when the quote form is opened or first touched and Send waits for it; `pps_wizard_email_handler()` puts the verdict in `$values['__spam']` for the shared pipeline and keeps no files without one) and the calculators' "Ask a question" — the calculators are not rebuilt: `pps_question_token_script()`, printed beside `PPS_CONFIG` on both render paths, fetches a token on the first pointer/touch/key on the page and adds `pps_tok` to any `pps_quote_question` fetch (nothing else is touched); `pps_ajax_quote_question()` judges it the same way (spam draft, nobody mailed). Gates: `tools-relay-test.php` (handler verdicts), `tools-form-token-test.php` (both scripts in a browser). |
| `pps-reorder.php`, `tools-reorder-wcpa-test.php` | Guest order lookup (`[pps_order_lookup]` shortcode) and single-item reorder for legacy/WCPA orders. Loaded by `pps-calculators.php`. **Quote / pay-link reorders (2026-10-26, owner: "When I go to reorder the cart is empty", order 87533):** those jobs are sold on product 83664 "Custom Order", which carries WCPA form 35714 "Custom Order - TFP" with a REQUIRED Project Price; the quote builds its order directly (`$order->add_product`, no cart), so its line has no WCPA answers, and the reorder's add was refused by WCPA (order-again "options changed", then "Field Project Price is required"), its checkout would have said "Addon data missing". Now a line WITHOUT `_WCPA_order_meta_data` (`pps_reorder_line_has_wcpa()`) skips WCPA's order-again filter, is added with `wcpaIgnore` and WCPA's own add-to-cart check removed for that one add (`pps_reorder_without_wcpa_validation()`, restored after — WCPA does the same to itself), and during `woocommerce_check_cart_items` (priority 1 → 999) the products held only by such lines read as form-less to WCPA's `has_form()` (`pps_reorder_wcpa_hide()` on its cached list); a line WITH WCPA answers is restored and checked by WCPA as before, and nothing changes for any ordinary WCPA add. **Refusals are visible:** the cart is WooCommerce's block cart, which prints no `wc_add_notice()`, so every refusal (expired link, lookup access older than 30 minutes, order/item/product gone, add refused) now redirects with `?pps_reorder_msg=<code>` and a fixed sentence from `pps_reorder_messages()` is printed above the cart with a link to /reorders/ (`pps_reorder_fail()`); an unknown code prints nothing. **The lookup page is never page-cached** (same day: WP Rocket was serving a /reorders/ cached 23 hours earlier whose `pps_lookup_nonce` WordPress no longer accepted, so EVERY lookup came back blank — no results, no error): `template_redirect` defines `DONOTCACHEPAGE` + `nocache_headers()` for any page holding `[pps_order_lookup]`, the shortcode defines it too, and a submit whose nonce fails now shows "That page had expired, so your lookup didn't go through" (`$error_kind = 'expired'`). After deploying, the stale cached copy must be purged once (saving the page does it). **The lookup's grant now reaches the next page:** WooCommerce gives a guest no session cookie until their cart holds something, so `pps_order_lookup_grant()` saved access to a session the browser never got, and EVERY reorder button pressed by a guest with an empty cart was refused (live check 2026-10-26: lookup OK → reorder → `access`). It now calls `set_customer_session_cookie( true )` first. **The job's description rides with it:** such a line's visible meta (Specs, Item, Project — not the old order's Requested delivery, Ship to or other dates, nor hidden keys; at most 12) is carried as `pps_reorder_meta` and shown in the cart and written onto the new order line, with "Reorder of: Order #N" (`pps_reorder_of`); without it the reorder reached production as a bare "Custom Order". **And the order date accepts the Arizona date too** (either the stored date or the shop-time date matches; harmless if they agree — 87533's turned out to be Oct 14 in both). `tools-reorder-wcpa-test.php` runs the real handler against a stand-in WCPA 5.5.0; the previous file fails 3 of its checks exactly as the owner saw (empty cart, three unseen errors). |
| `tools-share-cart-test.php` | **Share-cart links keep the specification (2026-11-12, owner: "after I send them a share-cart link any attempt to edit the cart results in a total reset of the product form").** The active plugin share-cart-url-for-woo saves a cart with `update_post_meta()` (saved carts: `update_user_meta()`), and WordPress `wp_unslash()`es what it stores — every `\"` (inch mark) in a line's `pps_metadata` JSON lost its backslash, so the JSON stopped parsing. Edit Specs then opened the calculator at its defaults (`editMode` true, no `reorder` payload — reproduced on production with a real link), and checkout wrote no Job Ticket, PPS-Spec, Add-ons or production start: order 87984 (two brochures from share link 87983) sat on the Ship Schedule as "custom" with no qty/size/must-ship. Fix, plugin untouched: every calculator line carries `pps_metadata_b64` (set on each session read, which is what the plugin does just before it saves); `pps_heal_cart_line()` on the session read and on `woocommerce_add_cart_item_data` (priority 1, before the line is keyed) puts the JSON back from that copy, or for a link saved before it with `pps_json_restore_escapes()` (re-escapes the stripped quotes; a quote before a comma that is followed by a JSON value is doubtful — "closes" first, then one, then two flipped, at most 3,000 tries, result must parse). `pps_repair_order_metadata()` runs once on admin_init (`pps_sharecart_repair_v1`, result stored there) over orders `created_via` "Direct - ShareCart": heals `_pps_metadata` and adds the missing Job Ticket / PPS-Spec / Add-ons / Production Paper / PPS-Production-Start, never replacing what is there, with an order note. Same day, found replaying it: **the brochure and greeting card restored paper only from the text list**, so any cardstock job came back from Edit Specs or a reorder on the default text paper at a lower price (14pt C2S 21×7 trifold: $565.73 → $396.75); `tools-paper-restore-patch.py` (one anchored edit, the live builds → `releases/2026-11-12-paper-restore/`, branch mirrors the same) looks in the cardstock list too, by label with or without " (Cardstock)". **The JSX source on `claude/design-it-online` still needs it.** **Any other code that stores cart contents through WordPress meta will do the same** — read `pps_metadata` through `pps_heal_metadata()` if you add one. |
| `tools-bot-check-retry-patch.py`, `tools-bot-check-retry-test.mjs` | **Uploads and Add to Order ride through the host's bot check (2026-11-12, owner: "several customers reporting that they're having 'difficulties' uploading their art"; Kylie 87988: "it says uploading artwork failed… tried the desktop and a mobile device").** The server's own bot protection (Cloudways, in front of WordPress — no plugin makes it; Cloudflare passes it through `cf-cache-status: DYNAMIC`, `content-type: text/html` with no charset) answers some requests with an HTML page titled "One moment, please..." (HTTP 200, ~0.2 s, reloads itself after 5 s) instead of passing them on. Measured on production with valid nonces: of 10 quick uploads in a row one was answered that way and the next went straight through; another run, the 4th; file size was not the trigger (the same 29 MB file passed after a pause). A calculator order sends several uploads back to back, so any order could meet it, and the calculators read the page as "Invalid server response (HTTP 200)": the customer's first file stopped the order ("Artwork upload error"), a later customer file stopped it, a generated deliverable (print-ready PDF, previews, manifest) was dropped in silence, and Add to Order said "The server sent back something we couldn't read". Now a response that IS that page (by its `<title>`, nothing else) is waited out and sent again — 1.5, 3, 6, 10 s — and only then explained ("our server's security check kept interrupting…"); it never reached WordPress, so resending cannot add a cart line twice. Patched into the live builds → `releases/2026-11-12-bot-check/` (all eight; brochure and greeting card on top of the paper-restore builds), branch mirrors the same; the test runs the lifted shipped functions against a fake server (patched 56/56, live 8/56). **The JSX source on `claude/design-it-online` still needs it.** Also seen: the live upload limit is **30 MB per file** (`maxUpload` 31,457,280, PHP's limit — the endpoint's own 200 MB check never applies); a customer's file over it is stopped with a "compress it" message, but a GENERATED print-ready PDF over it is skipped in silence (not `mustArrive`). Raising it is a Cloudways PHP setting (upload_max_filesize / post_max_size), not code. No upload refusal is recorded anywhere on the server except PHP-level codes in the error log. |
| `pps-upload-log.php`, `tools-upload-log-test.php`, `tools-upload-report-patch.py` | **Upload failures are recorded (2026-11-12, owner: "log failed uploads").** Until now only PHP-level codes reached the error log; everything else (the host's bot check, a 413/403 from in front of WordPress, a dropped connection, a file stopped in the browser for size, the endpoint's own refusals) left no trace. One list, `wp_options['pps_upload_failures']` (newest first, `PPS_UPLOAD_LOG_MAX` 200, autoload off), shown at **PPS Calculators → ⚠️ Upload Failures** with a 7-day count by kind and a Clear button. Server: every refusal in `pps_ajax_upload_artwork()` goes through `pps_upload_refuse()` (records, then the same `wp_send_json_error` as before), and a stale nonce is recorded with the unchanged `-1`/403 answer. Browser: the calculators call `ppsReportUploadFail()` — sendBeacon, else a keepalive fetch, never awaited, never throws — on the bot check answering an upload (once per file, not final), an over-limit file stopped before sending, every upload failure the customer is shown or a generated file skipped (`final` = the order stopped), a dropped/unreadable answer, and Add to Order failing; it posts to the public admin-ajax action `pps_upload_failure` (no nonce on purpose — a stale nonce is one of the things reported; bounded instead: `PPS_UPLOAD_LOG_IP_HOUR` (30) rows per IP an hour, every field cut and stripped, unknown codes become `refused`, same answer always). Stored per row: time, source, kind, reason, file name, size, HTTP status, page, product, final, device family ("iPhone Safari") and an 8-char hash of the IP — never the IP. Calculators patched on top of the bot-check builds → `releases/2026-11-12-upload-log/` (all eight), branch mirrors the same; `tools-bot-check-retry-test.mjs` now also checks the reports (96/96). **The JSX source on `claude/design-it-online` still needs both patches.** |
| `tools-colour-mix-fn.js`, `tools-colour-mix-patch.py`, `tools-colour-mix-test.mjs` | **Mixed colour handling is flagged at upload (2026-12-08, order 88090: front cover printed lighter than the back).** The customer's PDF (Affinity) blended the covers in sRGB, the inside in SWOP CMYK and the front cover in neither, with Display P3 images, so the pages converted differently. `window.ppsPdfColourMix(bytes)` reads every page's transparency-group colour space (object streams inflated with `DecompressionStream`) and `ppsAnalyzePdfRisks` adds "different colour settings on different pages (they may print as different shades — export as PDF/X in CMYK)" when RGB-blended pages sit beside CMYK-blended or unblended ones; on the saddle that is a warn-level preflight check (acknowledgment gate, manifest). All eight → `releases/2026-12-08-colour-mix/`, live 2026-12-08. **The JSX source on `claude/design-it-online` still needs it.** |
| `tools-coupon-link-patch.py`, `tools-coupon-link-test.cjs` | **Coupon book links keep every setting (2026-12-08, owner: "Wraparound Cover" and "Single Sided" don't appear in the link addresses).** The share link ("Save configuration") never wrote the binding style, sides, front/back colour, magnetic backer, outfold or perforation, so a link reopened as a padded, double-sided book at a lower price (100 × 10 pp wraparound single-sided: $342.61 → $282.39). Now written as `bindstyle`, `sides`, `frontcolor`, `backcolor`, `magnet`, `outfold`, `perf` and read back (unknown values ignored). Live build → `releases/2026-12-08-coupon-link/`, branch mirror the same; the test copies a link and reopens it (same price). **The JSX source on `claude/design-it-online` still needs it.** |
| `tools-dparallel-fold-patch.py`, `tools-dparallel-fold-page.cjs` | **Double-parallel fold: 3D preview, template and downloadable preview (2026-12-10, owner: "panels clipping through"; "I can't download a copy as I can with the booklet 3D preview"; "a dbl gate fold is ends in then center. A double parallel is half and half again").** The old 3D fold folded the right half over the front, then the pair again around an axis on the bottom layer, so panel 3 swung through panels 1 and 4 and an inside panel showed as the cover; and the `dparallel4` template named the two MIDDLE panels Back/Front with both ends shorter — a double gate's layout. Now, half then half again: fold 1 (centre) swings panels 1+2 behind 3+4, fold 2 swings 3 (with 2) behind 4; front to back 4 (Front cover) · 1 · 2 · 3 (Back cover), the roll fold's convention (front cover on the right end). Template labels "Inner Left, Inner Right, Back, Front"; the panels wrapped inside the outer crease (1, 2) are the shorter ones, `OFFSETS.dparallel4` [-1,-1,1,1] × 1/32″ (was [-1,1,1,-1]) — this moves the template's fold lines. Same fold in the downloadable preview, and the 3D modal gets "⬇ Share / Download HTML" like the booklet's (`window.__ppsFoldPreviewHtml` → SheetPreview's `buildPreviewHtml()`; needs artwork). Brochure, postcard and greeting card (all three carry the fold). Live builds → `releases/2026-12-10-dparallel/`, branch mirrors the same. **The JSX source on `claude/design-it-online` still needs it.** |
| `pps-term-shortcodes.php` | Everything that makes a `product_cat` archive and `/shop/` look the way they do: category URL routing/redirects, the modern card CSS, the shop masthead, the guided `[pps_cat_wizard]`, the attribute shortcodes and the preset lineup. See "Category page composition" below. |
| `docs/MASTER_PRICING_LOGIC.md` | Single source of truth for pricing strategy, applied values, rollback notes, knob-tuning patterns. **Read before suggesting any formula change.** |
| `docs/PRICING_MATRIX.md` + `docs/pricing-matrix.json` | Captured output: what all 8 calculators actually quote across size, paper and page count (1,816 points), read from the rendered UI rather than the constants. Reference *and* regression gate — re-run before/after any pricing or styling port and diff. Regenerate with `tools-pricing-matrix.mjs`. |
| `ups-zone-map-seed.json` | UPS Ground transit days by 3-digit ZIP prefix (1000 entries) |
| `docs/GO_LIVE_RUNBOOK.md` | The 3.0 go-live: staging de-bloat (Phase 0), selective order-table pull live→staging, freeze-window sequence, auto-increment fix, staging→production push, verification. HPOS confirmed on live. **Read before any go-live or cross-site DB work.** |
| `docs/PPS_3.1_WC11_PLAN.md` | **The release after go-live**: WooCommerce 11 + Action Scheduler 4.0 update for both sites, compatibility test matrix (Drive/AS artwork pipeline is the top risk), default-on feature postures (POS, abandoned-cart stays OFF), hardening riders. Binding rule it carries: **version freeze — no WC/WP/plugin updates on either site during the go-live window**; WC 11 lands in 3.1, both sites together. |
| `docs/NEW_PROOFER_BRIEF.md` | **The build brief for the next proofer**: the job in the printer's words, the nine incidents that became requirements, twelve requirements each with the test that proves it, build order by phase with exit gates, per-product definition of done. Read it for direction, `PROOFER_BRIEF.md` for the code. |
| `docs/ADDRESS_VALIDATION_SETUP.md` | **Owner + support brief for the address checks:** what customers see, what it costs, the Google Cloud setup step by step (billing, enable Address Validation API, daily quota 150, IP-restricted key, paste into PPS Config), how to check it works without reading credentials (`pps_addrv_spend`), how to turn it off. |
| `pps-openai-feed.php`, `tools-openai-feed-test.php`, `pps-catalog.php`, `pps-product-feed.php` | **The ChatGPT product feed** (Businesses in ChatGPT, 2026-11-11; **live on production from `931b4e8`**, 31 rows): `/pps-openai-feed.csv` (the link Business Hub takes) and `.jsonl`, OpenAI's spec. Never a second price: products come through `pps_catalog_report()` / `pps_product_price_facts()` exactly as the Google feed's (`price` = g:price, `sale_price` = g:sale_price); presets OFF by default (owner 2026-11-11: products only; `pps_openai_feed.presets` true turns them on, priced as their own page's schema — `offer_price` override, else `price_from`; none = left out); contract products (`_pps_contract`) left out — the one difference from Google's item set. Checkout off, `shipping_price` 0.00 USD, `accepts_returns` false. `?debug=1` (admin) names every omission. `pps-catalog.php` and `pps-product-feed.php` are the live bytes of `claude/design-it-online` (15,324 / 22,793), brought here unchanged for the test. `tools-openai-feed-test.php` renders both feeds and fails on any price difference; `--snapshot` / `--live` modes run it on the real catalog. See `docs/CHATGPT_BUSINESS_BRIEF.md` §6a–6b; owner-facing: `docs/CHATGPT_BUSINESS_PROFILE.md` (Business Hub profile wording), `docs/CHATGPT_BUSINESS_AGENT.md` (Business Agent draft). |
| `docs/CHATGPT_BUSINESS_BRIEF.md` | **Brief for a dedicated session (2026-11-11): PPS as an early adopter of Businesses in ChatGPT** (beta, 2026-11-10) — owner claims the business in Business Hub, an OpenAI-format product feed built from the same price resolver as the Google feed (`pps_product_price_facts()`; `pps-product-feed.php`/`pps-catalog.php` live on `claude/design-it-online`), a Business Agent that never quotes exact prices, measuring ChatGPT orders, an optional ChatGPT app later. Lists what to re-verify on openai.com first. |
| `docs/MISSIVE_PANEL_BRIEF.md` | **Brief for a dedicated Missive-panel session (2026-11-28).** The map over the five Missive rows above: what each surface does, live bytes vs repo (panel, ship, ship-to and analytics identical to this branch; **`pps-missive-impose.php` is now owned by the imposition branch** — live 17,930 = `8d24670`, this branch's copy is older, never deploy it), the live switches (state/due edits, subtask creation, label buying all ON), auth and Missive API writes, the rules that bite (no `.alert`, four Missive calls only, every write behind a switch), open items, and how to start (reset the branch to origin first — a fresh container had it on `pps-pricing-config`'s history). |
| `docs/ORDER_STATUS_UPDATES_BRIEF.md` | **Proposal, not built:** customer/staff order status updates. Today a customer hears once (payment); Shippo marks orders Completed with tracking in a PRIVATE note and the WooCommerce Completed email is OFF. Proposes stages as admin-editable data (`pps_order_stages`), stage in order meta (never custom WC statuses — Shippo syncs by status), automatic transitions (payment, production start, Shippo label, Shippo delivered webhook), templated emails, lookup-page timeline; phased, with owner decisions listed. |
| `docs/PROOFER_SINCE_HANDOFF.md` | The delta after the two proofer briefs (2026-09-26 → 2026-09-30): what the calculators and server changed that the new proofer must match — staple count, snapped page counts, hardcopy-proof address, flats' `back`/`backBlank`, Drive names as an imposition contract. Read after `PROOFER_BRIEF.md`. |
| `docs/PROOFER_BRIEF.md` | **Start here for anything proofing.** Handover brief: file inventory, running the eleven suites (ten live), the old modal's origin/vulnerabilities/per-product usage, the new proofer's design decisions and handshake, modal→proofer parity checklist, the saddle→all-products adaptation plan, invariants, and case studies (incl. order 87152's unscannable QR). |
| `proof-ui-draft.html` | **The new proof surface.** Standalone document, embeddable by a host — see "Proofing" below. Vanilla JS, its own pdf.js/pdf-lib, eleven test suites (ten live — see `docs/PROOFER_BRIEF.md` §1.2). Not a component: the calculator frames it. |
| `pps-html-deploy.php` | How calculators actually reach production. Also owns retention (v1.5.0): after each deploy it prunes superseded extracted scripts and trims the deploy archive. Accepts `calc-*.html` plus `proof-ui-draft.html` — an explicit list, because this directory is writable by a deploy tool.  Watches `wp-content/plugins/pps-calculators/_pending_html/`; the next WP request copies `*.html` into `wp-content/uploads/pps-calculators/`, updates the registry, archives the source under `_pending_html/_archive/`, and logs to `wp_options['pps_html_deploy_log_v2']`. Also hosts the Bulk Upload admin page (`admin.php?page=pps-bulk-upload`). |
| `pps-proof-status.php` | Makes `SelfApproved` mean someone signed off in the proofer, rather than "did not buy a staff proof". Rewrites only that token in PPS-Spec, adds a `PPS-Proof` item meta, notes the order when artwork arrived unapproved. **On staging, NOT in `active_plugins` on either site** — until it is activated, every order still reads `SelfApproved`. |
| `pps-delivery-date-guard.php` | Floors `_pps_delivery_date` to a working day and keeps pi-edd off registry line items. **Deployed and active on both sites 2026-09-15** (pinned to `e0bc851`, 12,311 bytes, added to `active_plugins` immediately after `pps-calculators.php`). Reviewed 2026-09-15: its two pi-edd filter names were verified against the installed plugin and are real, but **the order note was being written from `woocommerce_checkout_create_order_line_item`, where the order has no ID yet** — `add_order_note()` returns 0 without writing, so the one mechanism meant to stop a silent correction was itself silent. The note now waits for `woocommerce_checkout_order_processed` / the Store API twin. Also corrected: pi-edd already switches itself off for virtual products, so it was never the source of the Sunday on order 87105 — that came from our side. `tools-delivery-date-guard-test.php` is the gate (32 checks). |
| `tools-proof-slots-test.mjs`, `tools-prepress-flag-test.mjs` | The two proofer blockers closed on 2026-09-13. The first drives the proofer over its real job message with `slots` and proves per-page uploads land on their pages, beat the whole-file art where they overlap, and survive an out-of-range page. The second reads `pps-calculators.php` for the whole server chain (cart data, session key, item meta, spec token, order note, proof-hash drop) and runs the shipped submit function of all eight compiled calculators to prove the flag is posted when — and only when — the escape hatch was taken. |
| `tools-order-e2e-test.mjs` | The whole order against a fake WordPress: a real PDF through the real uploader and proof modal on the compiled saddle AND perfect-bound builds, then Add to Order against a mocked admin-ajax (bare `-1` for a wrong nonce, JSON otherwise) and a cart page. Proves the nonce retry and the package contents (raw first, no `.html`, previews + manifest listed) where the customer actually meets them. Needs `parity-saddle.html` and `parity-pb.html` in the harness dir. |
| `tools-nonce-strategy-test.mjs`, `tools-order-gates-test.mjs` | Ordering-path gates (2026-09-12 audit). The first runs the SHIPPED `submitToWooCommerce` out of every compiled calculator under a fake browser: baked nonce first, admin-ajax refresh on `-1`, REST fallback, reload message, WAF 403 named as a block, preset slug posted, reference files as supplementary deliverables, a refused supplementary never aborting (the perfect-bound `.html` bug). The second drives the saddle harness: "Upload Art with Order" with no file is stopped, and the mobile bar shows the pricing error instead of a dead button. Run both after touching any calculator's submit path or Panel. |
| `tools-proof-serve.mjs` | Harness for the proofer's suites. They cannot run over `file://` (pdf.js needs a real origin), so this serves the tree on 127.0.0.1:8137 and the pinned libraries under `/vendor/`. Populate `proof-vendor/` with `tools-proof-vendor.mjs` first. |
| `tools-proof-vendor.mjs` | One command to install the proofer's pinned pdf.js/pdf-lib into `proof-vendor/` and restore the calculators' pdf.js afterwards. The two majors cannot share one `node_modules`. |
| `tools-delivery-date-guard-test.php` | Drives `pps-delivery-date-guard.php` against stubs: a Sunday moves to the Monday and the human-readable twin moves with it, a good date is untouched, `2026-13-45` is refused rather than rolled over, a shop that is never open leaves the date alone rather than replacing it with one a year out, and the order note lands exactly once across both checkout hooks. Also pins the two pi-edd filter NAMES and arg counts — a filter that does not exist fails silently and would leave that whole section looking like it worked. |
| `tools-order-blockers-test.mjs` | The two guards from the 2026-09-15 checkout blocker: the registry (not the database) decides whether WCPA owns a product, and a refused checkout on a calculator cart is recorded to `pps_checkout_refusals` instead of costing a silent order. Also pins the things that stop the tripwire becoming the failure it watches for — wrapped, bounded, autoload-off, scoped to PPS carts. |
| `tools-closure-engine-test.mjs` | **The shop closes, and every calculator has to know it.** Static half pins the config path (`_CFG.closures`, never the `pcf` sub-array) and that no bare weekend test survives in the counting loops; behavioural half extracts `isBusinessDay`/`addBusinessDays`/`businessDaysBetween` out of each COMPILED build and runs them against a real holiday. Confirmed to discriminate — against the pre-fix brochure, `addBusinessDays(Wed 25 Nov, 1)` returns Thanksgiving. 72 checks. |
| `tools-flat-print-dpi-test.mjs` | **The print file a flat ships must be the upload at print resolution, not the screen preview blown up.** Drives each compiled flat build like a customer with a two-page PDF carrying a QR code at order 87171's module size, pulls the print-ready PDF out of the mocked upload, and checks: bleed sheet at 300 DPI, QR decodes on every side, modules crisp (mid-grey share under 5% — the old build measured 36%, a half-pixel placement 20%), manifest names the print source. Needs `flat-<calc>.html` harness copies on :8137; `PPS_FLAT_PAGES` selects builds, which is how it was run against the pre-fix brochure to prove it fails there. |
| `tools-book-print-dpi-test.mjs` | The same measurement on the three booklets, because "they render at `DPI / 72`" was a line of code, not a file. An 8-page 6″ × 9″ PDF (misses the raw path by 0.25″, as order 87152 did) with a QR at the customer's module size on every page, through saddle, perfect bound and coupon; every page of the uploaded print-ready file must be the bleed sheet at 300 DPI, decode, and be crisp. First run, 2026-09-21: all three resampled every page through a half-pixel offset (20% mid-grey), and perfect bound + coupon printed the reconciled back cover from its 108 DPI thumbnail (50%) because they picked the PDF page by display index. Both fixed the same day. |
| `tools-job-health-test.php` | Drives `pps-job-health.php` against stubs: a hand-built PDF with 300 DPI page images passes, one with 144 DPI page images (87171's shape) is flagged, a vector PDF is named as such, a non-PDF is refused; the line-item hook writes the check onto the order and the end of the Job Ticket, the raw PDF is measured when there is no print-ready file, image uploads are left alone, a file already moved to Drive reads "not checked"; the note lands exactly once across both order-processed hooks; the digest groups all six exception kinds, ignores non-calculator lines, strips tags, mails only the office and only when non-empty, and a first run does not replay the whole refusal log. |
| `tools-job-ticket-test.mjs` | **The Job Ticket: one block, first on the order, that production runs the job from.** Runs `pps_job_ticket()` under php (calculator pairs first and in order, then art status, files, production start, must-ship, delivery with rush flag, ship-to on one line, shipment estimate; a legacy order still gets a block from its summary; prepress review reads NOT APPROVED) and runs `buildTicket()` out of every compiled build on sample configs (booklets name binding, inside and cover; flats name paper, print and fold; all name finishing, proof type and, for a hardcopy proof, where it goes). |
| `tools-addons-meta-test.mjs` | **Add-ons reach the order as words, on their own line, from every calculator.** Extracts `pps_order_addons()` from the plugin and runs it under php (calculator list used verbatim; a legacy summary keeps its finishing lines and drops paper/colour/rush/ship-to), extracts `buildAddons` plus the option tables it reads from every COMPILED build and checks sample configs against the expected labels, and pins that perfect bound and coupon book now put outfold / perforation / magnetic backer in the summary. Until 2026-09-21 the spec builder skipped every summary line with a colon in it, which silently dropped every flat's "Coating: …", "Perforation: …", "Bundling: …" and "Round Corner: …" from PPS-Spec, and those two booklets never wrote outfold or perforation anywhere a person reads. |
| `tools-multi-file-upload-test.mjs` | **Every file the customer chose reaches the order.** Drives the compiled saddle, perfect-bound and coupon builds (`parity-saddle.html`, `parity-pb.html`, `slot-coupon.html`): twenty images on a staff-proof order must all upload, in order, and be listed for Drive; a slot replacement keeps the twenty and adds `page_003_<name>`; approve-then-Review must be refused at Add to Order. Then the five flats (`flat-<calc>.html`): a back uploaded on its own slot reaches the order, two files dropped together become front and back, a slot replacement replaces, and changed art after approval is refused. Written for order 87273 (twenty JPGs chosen, `1.jpg` received). `PPS_MULTI_PAGES` / `PPS_MULTI_FLATS` select builds — the pre-fix coupon build fails 5 of 13, the pre-fix flats 18 of 31. |
| `tools-gdrive-missing-test.php`, `tools-edit-artwork-test.php` | The 2026-09-26 sweep's server half. The first lifts `pps_process_artwork_upload()` out of `pps-gdrive.php` and runs it against a fake Drive: twenty files listed and one on the server names the nineteen instead of assuming them uploaded; a reorder reusing old art creates no empty folder; a retry after a partial upload converges quietly; the tenth failure notes the order. The second lifts `pps_carry_edit_artwork()` and checks an edit keeps every file and the NOT APPROVED flag, drops the hash, and lets new artwork replace the old. Both were run against the pre-fix files and fail there (5 checks each). |
| `tools-order-fields-test.mjs` | **What the customer typed and chose reaches the order, on all eight.** A Canva order with no link is stopped; with one, the link and Special Instructions ride in the metadata and on the Job Ticket; a reorder says "Reorder of order #…"; a flat given a 4-page PDF names the pages that will not print; a booklet batch holding a PDF is refused and one holding an unreadable image names it. `PPS_FIELDS_PAGES` selects builds — the live builds failed every check. |
| `tools-order-junctures-test.mjs`, `tools-order-inputs-test.mjs`, `tools-server-junctures-test.php`, `tools-upload-endpoint-test.php` | The 2026-09-27 juncture sweep (see "Junctures" below). Browser, all eight: a four-digit ZIP stops the order before upload and names the fix; a picked date that can no longer be met stops Add to Order; the quote re-runs when the shop day moves (Playwright clock); a hardcopy proof address survives an edit and a blank one stops the order. Inputs: bad values from links, reorders, defaults and the config either become a makeable job or say why. PHP: closures/timezone that cannot stop checkout, the stale-quote rule (and that a Friday cart is fine on Saturday), PPS-Spec for flats, art status by artwork option, the add-to-cart guards, the sticker paper report; the upload endpoint's sniffing. The live code fails 56/64, 32/33, 17/18 and 3/9. |
| `tools-requote-storeapi-test.php` | **A cart paid on a later day, through WooCommerce's real request sequence.** Lifts the re-quote, its hooks and the price hook out of `pps-calculators.php` and drives them through a fake WooCommerce that sequences requests as 10.9 does (block checkout preload, checkout PUT, Place Order → `validate_cart` → 409 carrying the totals already computed, the session written only by `set_session()`; classic cart page and classic checkout in a second child process without `REST_REQUEST`). Every scenario checks two promises: the amount charged is the last total a response put on screen, and the order goes through by the second press. The 2026-09-27 code fails 17 of 28. |
| `tools-address-check-test.mjs`, `tools-address-verify-test.php` | **The delivery address is checked, and nothing about it can block an order** (2026-10-04, see "Shipping address checks" below). Browser, all eight: a ZIP in another state is shown under the field and asked about at Add to Order (go back, or keep it); a state typed into City is tidied; a PO Box quotes exactly one more transit day and says so; with Verify Addresses on, Shippo's answers become questions ("Did you mean …?", missing apartment, not found), a correction that moves the ZIP re-quotes before ordering, and a failure or a 6 s timeout orders marked "not checked"; the proof address gets the same; every answer reaches the metadata and Job Ticket. PHP: Shippo answers classified as tuned on 50 real orders, the endpoint's gating, cache, per-IP limit and daily cap, PO Box recognition, one ship-to per cart, the digest section. The live builds fail every check. |
| `pps-zip-city.php`, `tools-build-zip-city.mjs` | The free ZIP → city table behind the address hint (41,488 ZIPs, ~1.2 MB, a PHP array so opcache holds it). GENERATED from GeoNames US postal codes (CC BY 4.0, www.geonames.org) — never edit; rebuild with `node tools-build-zip-city.mjs US.txt > pps-zip-city.php`. Only loaded by `/pps/v1/shipping/verify`; refuses to run outside WordPress. |
| `tools-slot-upload-test.mjs` | Building a booklet a page at a time, on the compiled saddle AND coupon-book builds: three single-page PDFs land on three different slots and accumulate, a multi-page PDF on a slot still replaces the whole book. `PPS_CALC_PAGE` points it at another build — how the pre-fix one was run to confirm it fails there (it does, 5 checks). |
| `tools-proof-size-check-test.mjs` | The "Built to the ordered size" preflight across six shapes. It warned on every correctly-bled file, because a print file with bleed is trim + 2 × bleed and most tools write no TrimBox — and the check's own no-TrimBox branch could never fire, since pdf-lib answers `getTrimBox()` with the MediaBox when there is none. A check that warns on good files is worse than no check: it feeds the acknowledgment gate, so it teaches people to tick past it. The allowance is only where the page stands in for a missing TrimBox; a declared TrimBox still has to match exactly. |
| `tools-proof-progress-test.mjs`, `tools-proof-blank-pages-test.mjs` | The two staging findings of 2026-09-13. The first records every value the approve readout ever holds via MutationObserver, so a progress bar that is updated but never *painted* fails exactly as a missing one would; it also pins that a failure names the step it stopped at. The second pins that an unsupplied page on a hosted job is blank, flagged and in the manifest — and that standalone still draws the demo booklet. |
| `tools-proof-ui-draft-test.mjs`, `-preflight-`, `-mobile-`, `-style-`, `tools-proof-embed-test.mjs`, `tools-proof-integration-test.mjs` | The proofer's original six suites: engine, PDF preflight, touch layout, **design parity**, the host seam, and the calculator round trip. Five more were added 2026-09-13 (slots, progress, blank pages, size check, prepress flag); `docs/PROOFER_BRIEF.md` §1.2 lists all eleven with the run recipe. Run every live suite after any proofer change. The style suite reads the palette out of `calc-preview-test.html` rather than copying it, so the two documents cannot drift apart, and it fails any rule whose `var()` does not resolve — which is how a whole panel once rendered unstyled without anyone noticing. |
| `pps-theme/` | Custom WordPress theme replacing Astra Pro — owns site chrome, typography, color tokens, WooCommerce shell. Stays out of the calculator plugin's way. `pps-theme/preview.html` is a Pages-served standalone preview of the header. |
| `designer/` | **Spike.** Print-first layout editor (Vite + React + TS) — the document *is* a product; press-PDF export with CMYK, bleed/trim boxes and subset font embedding. Unlike the calculators this is a real build, not a single inline-Babel HTML. `dist/` is committed for Pages. **Read `docs/DESIGNER_SPIKE.md` before touching it** — it records what's proven vs faked and the next steps in order. Run `cd designer && npm test` after any change to `src/export/pdf.ts`. |

## Per-page slot uploads

"Upload pages individually" is a grid of page slots; a file dropped on one is
that page's artwork, and the original File is kept in `slotFilesRef` so full
quality rides to the order and to the proofer as `slots`.

**A single-page PDF on a slot belongs to that slot.** Until 2026-09-13
`handleSlotFile()` sent *any* PDF to `processFiles()`, which replaces the whole
book — so the second single-page PDF wiped the first, only one ever stuck, and
`slotFilesRef` was never written, which meant the proof got art for one page and
nothing for the rest. Single-page PDFs are what design tools export, so this was
the common case, not an edge one. A genuinely multi-page PDF still replaces the
book; that is a different intent.

Affected saddle and coupon-book, which shared the code. Perfect bound already
took page 1 only; the five flats have front/back sheet slots and were always
right. `tools-slot-upload-test.mjs` is the gate, and it runs against both the
saddle and coupon builds.

## Every original reaches the order

On the three booklets, `allOriginals()` is the one list of what the customer supplied — the
whole multi-file selection, a separate wraparound cover, and each slot file named
`page_NNN_<name>` (1-based). **Every artwork emit that is not the approval package sends
it**: the upload handler, slot add/remove, and every approval revocation.

Until 2026-09-25 the upload handler sent `[fileList[0]]` and the slot handlers sent the slot
files alone; the full list existed only inside self-approval. So every staff- or
hardcopy-proof order built from several files reached production with file 1 of N, from
March onwards, silently. Order 87273: twenty JPGs chosen, `1.jpg` received. Perfect bound and
coupon also cleared approval in the panel without telling the order, so a changed job could
ship its old approved package; they now revoke on the order as the saddle does.
`tools-multi-file-upload-test.mjs` is the gate. See `docs/PROOFER_BRIEF.md` §9.6.

**The sweep that followed (2026-09-26) found the same loss in five more places**, all fixed
and each gated by a test that was first run against the live build and failed there:

- **The five flats** told the order only about the main drop zone. A side uploaded or
  replaced through its own slot, or removed, never reached it (a staff-proof front + back
  order shipped the front alone); two files dropped together kept the first and dropped the
  second in silence; clearing an approval left the order holding the old approved package.
  Now `allOriginals()` (front file, back file) and an effect on `[frontArt, backArt,
  approved]` keep the order in step, a second dropped file becomes the back on a two-sided
  job, and anything unusable is named to the customer. `tools-multi-file-upload-test.mjs`
  (flat section; the live flats fail 18 checks).
- **The upload step, all eight calculators.** A customer file after the first — or a
  reference file — that was refused or over the size limit was skipped with a
  `console.warn` and the order went through. Now `mustArrive` (everything except the
  generated `_print-ready.pdf` / `_preview*` / `_manipulation_manifest.txt`) stops the order
  with the file named and "your order has not been placed". `tools-nonce-strategy-test.mjs` S14.
- **Editing a cart line** that keeps its artwork rebuilt the line from the POST, which is one
  path: files 2..N, the approval package and a prepress-review flag were dropped with the
  old line. `pps_carry_edit_artwork()` carries them (never the proof hash).
  `tools-edit-artwork-test.php`.
- **The Drive uploader** assumed any missing file after the first had already gone up,
  created the order folder before it knew anything would upload (an empty folder for a
  reorder reusing old art, plus ten silent retries), and stopped after ten failed attempts
  without a word. It now records what it uploaded (`_pps_drive_done`), names a file that was
  never on the server in an order note and `_pps_drive_missing`, creates the folder only
  when a file is about to go up, and notes the order when it gives up.
  `tools-gdrive-missing-test.php`.
- **The daily exceptions email** gains "Customer artwork that did not reach Google Drive".

**Second pass, same day** — asking the same question of fields, failure paths and the copies:

- **Canva orders.** The three booklets never put the Canva link or the customer's Special
  Instructions into the order at all; the flats kept the instructions only in the metadata
  blob; nothing required a link, so a Canva order could arrive with no art and no link; and
  a cart edit emptied the link (never read back from the edit config). All eight now carry
  both, put them on the Job Ticket, and refuse a Canva order with no link.
- **Drive down.** `pps_process_artwork_upload()` returned with a log line — no retry, no
  note, no attempt counted — when Drive was disconnected or the parent folder unset. Every
  path now goes through `pps_gdrive_retry_later()` (note once, retry with backoff, note on
  giving up); reconnecting runs `pps_gdrive_resume_waiting()`. On Hold orders now upload
  too. **Drive file names are a contract** — the imposition tool matches the folder
  listing against `_pps_artwork_files` names exactly (`pps_impose_item_artwork`), so files
  go up under the listed name, unchanged. An "Item N - …" prefix shipped on 2026-09-26
  broke that match on multi-job orders and was reverted on 2026-09-27; each item now
  records `_pps_drive_ids` (name → Drive file id) so same-named files across jobs can be
  told apart once imposition reads it.
- **The digest judges the outcome, not the path:** any processing/on-hold order whose
  artwork is not on Drive two hours after it was placed is listed, whatever the reason, and
  a disconnected Drive is said at the top.
- **The flats** name PDF pages that will not print (a 4-page PDF on a two-sided job).
- **Reorders** say what they reorder: the link carries `reorderOf`, the ticket reads
  "Reorder of order #…". (Reorders never carried the old artwork; the customer uploads
  again, so nothing was being lost — only the pointer to the earlier files.)
- **The booklet batch reader** (`extractImagePages`, one version in all three now) dropped
  any non-image file silently, test-loaded only the first image, and the copies disagreed
  about an unreadable one (skipped on perfect bound/coupon, hung on saddle). A mixed
  images-plus-PDF batch is refused with the reason; an unreadable image is named.
- **A PDF dropped on one page slot printed at 108 DPI** on all three booklets — the print
  file was built from the slot's screen preview (50.5% mid-grey on the QR; 87171's
  failure again). `ppsSlotPdfCanvas()` renders it from its bytes at print DPI; pages carry
  `slotFile`. `tools-book-print-dpi-test.mjs` slot mode is the gate (0.0% after).
- **Drift found by the function-hash sweep:** perfect bound and coupon did not clear the
  panel's approval when a slot changed (the order refused while the panel said approved),
  and perfect bound kept page 1 of a multi-page PDF dropped on a slot. Both aligned with
  the saddle. `tools-order-fields-test.mjs` gates the field and batch items (the live
  builds fail all 45 field checks and all six batch checks).

## Shipping address checks (2026-10-04)

Until now nothing asked whether a delivery address was real: the calculator checked four
fields were filled and the ZIP looked like a ZIP; the server re-checked the ZIP's shape. A
sample of the 50 most recent orders through Shippo (2026-10-04) found one real error —
87238, a South Dakota ZIP entered as AZ — plus campus/office suites postal data does not
list, a campus ZIP filed under another, a state typed into City ("Fayetteville, TN" with TN
chosen), and order notes that dropped line 2. Now, on all eight calculators and every one a
question with a "keep it as entered" answer (owner: nobody is blocked at ordering):

- **ZIP vs state**, local, free: `PPS_ZIP3_STATES` (USPS prefix → state). Shown under the
  field as soon as both are filled, asked at Add to Order. Asked, not refused, because a ZIP
  can straddle a state line. Military prefixes are not in the table (already refused).
- **PO Box**: `ppsIsPoBox()` adds `PCF.po_box_extra_days` (default 1) to `transitDays` —
  Ground Advantage, since UPS cannot deliver one. See MASTER_PRICING_LOGIC "PO Box delivery".
- **Postal check**: `POST /pps/v1/shipping/verify` → Shippo v2 `addresses/validate`, once, at
  Add to Order, **only when PPS Config → Shippo Integration → "Verify Addresses" is 1**
  (`pcf.address_verify`, default 0 — Shippo charges 2¢ per US address). Public endpoint,
  so: 30-day cache per address, 10 lookups/minute/IP, `PPS_ADDR_VERIFY_DAILY_CAP` (300) a day;
  running count in `wp_options['pps_addrv_spend']`. Every failure answers `unavailable` with
  HTTP 200 and the calculator orders, marked "not checked"; it also gives up after 6 s.
  `pps_addr_verify_classify()` was tuned on the sample: abbreviations, case, a street suffix,
  a direction word, `#` vs `Apt` and an added ZIP+4 are NOT corrections; a building postal
  data does not hold (low confidence / `address_found_non_postal_match`) is verified, never
  "not found", and gets no suggestion (its suggestion drops the building name); a suite the
  data does not list (`address_confirmed_invalid_secondary`) is noted on the ticket, not
  asked about; a different street, city, state or 5-digit ZIP is "Did you mean …?". A
  correction that moves the ZIP, state or PO Box answer stops once ("check the date and
  price, then press again"), because the quote on screen was for another destination.
- **Hardcopy proof address** sent elsewhere gets the same questions, and the military refusal.
- **What reaches the order**: `addrCheck`, `proofAddrCheck`, `poBox` in the metadata; Job
  Ticket lines "Address check: …", "PO Box: …"; the order note names a PO Box and now carries
  line 2; the daily email has "Address the postal check could not confirm (customer kept
  it)" (`pps_addr_check_problems()`).
- **One ship-to per cart**: the checkout used to be pre-filled from the calculator line
  added LAST while the order shipped to the line added FIRST. `pps_prefill_from_cart()` now
  fills it from the first calculator line with a whole address (the order's rule), after an
  edit has removed the old line, and again when a line is removed — only when the cart's
  ship-to actually changed, so an address typed over at checkout is left alone.

The confirm dialogs read "OK: … / Cancel: …" because they are `window.confirm`, like the
two-sided-flat question. OK is always the fixing path (go back / use the suggestion).

**Second version, DRAFT on the branch, not deployed (owner 2026-10-04: "suggest after the
street address is completed, not every keystroke"; cheaper provider):**

- **Checked when the address is finished.** `PpsShipNotes` listens for focus leaving any
  `pps-ship-*` field; when the address is complete (street, city, state, valid ZIP) and has
  not been checked, it calls `/shipping/verify` once and shows the answer under the fields —
  "Did you mean …? [Use this address] [Keep mine]", "may need an apartment number [Add one]
  [None needed]", "couldn't find this address [It's correct]", "✓ Address verified". Typing
  never calls anything. An answer given there is remembered (`_ADDR_ANSWERS`), so Add to Order
  does not ask again; Add to Order still asks if the customer never left the fields (autofill
  then a straight click). Taking a suggestion that moves the ZIP updates the quote before
  ordering, so the "check the price and press again" stop rarely happens.
- **Google Address Validation is the provider when a Google key is set**
  (`pcf.google_address_api_key`, else the SEO tab's `places_api_key`), Shippo otherwise.
  Server-side `validateAddress` with `enableUspsCass` is Google's "Pro" SKU: 5,000 free a
  month, $17/1,000 after — our volume is ~300–450 a month, so $0. The key goes in the
  `X-Goog-Api-Key` header, never the URL. `pps_addr_verify_classify_google()` maps USPS's
  delivery-point answer (Y/S/D/N) and Google's verdict onto the same statuses as Shippo, with
  the same leniency (a building Google places but USPS does not deliver by name is verified,
  low confidence). `pps_addrv_spend` counts per provider. The Google key needs "Address
  Validation API" enabled in its Cloud project.
- **Free ZIP → city hint, always on**, whether or not verification is: the same call with
  `localOnly` returns `cityHint` from `pps-zip-city.php` — a misspelt city ("Pheonix") gets
  "Did you mean Phoenix? [Use Phoenix] [Keep …]"; any city in the same three-digit ZIP area is
  accepted (85086 is "Phoenix" in GeoNames, "New River" to the shop), and it never asks or stops.
- **Keys out of the browser**: `pps_get_public_config()` sent the whole SEO block to every
  calculator page, Places API key included; it now drops `seo.places_api_key` and the new
  Google key. If a Places key was set, rotate it after this deploys.

Gates: `tools-address-check-test.mjs` (inline section: nothing sent while typing, one call
on leaving, suggestion taken/kept/none-needed settled without a second question, the city
hint with verification off) and `tools-address-verify-test.php` (Google classifier on the
sample's shapes, the city hint, provider choice, key in header, localOnly spends nothing,
key scrub).

**Deployed 2026-10-04 at `482509f`**: production (3 PHP files + all eight calculators) and
staging (3 PHP files + seven calculators). Staging's saddle was left as the proofer session's
build (`claude/proofer-parity-staging`, PR #56), which predates this, so the address checks are
not on staging's saddle until that branch takes them. Verify Addresses is OFF on both sites.

**Where the draft stands (2026-10-05).** Another session deployed `773e1d3` to production at
08:45 UTC. Its PHP is backward compatible and is still live (the endpoint, the Google
classifier, `pps-zip-city.php`, the key scrub). Its calculators were not: every one crashed
with React error #321 as soon as Shipping & Delivery opened. The cause was that `PpsShipNotes`
called `React.useState` and friends through the global, and WordPress loads a second React
after the calculator, which takes `window.React` over. Hooks from that copy have no renderer,
so they throw. The production calculators were rolled back to `482509f` at 10:24 UTC.

**Rule: hooks always come from the destructure at the top of the calculator**
(`const { useState, … } = React;`), never `React.useX`. `f845122` fixes this, and
`tools-address-check-test.mjs` now loads a second React on the page; it fails on `773e1d3`.
`f845122` is on staging (seven calculators; the saddle is still the proofer's build).
Production gets it only when the owner says so.

## Shop closures — the calculators are copies, not modules

Closures live at the **top level** of the injected config, beside `pcf`, never inside
it: `pps_get_closures()` reads `$cfg['closures']` and `pps_get_public_config()` treats
`$cfg['pcf']` as its own sub-array. The calculators read `_CFG.closures`, where
`_CFG = PPS_CONFIG.calc`.

Until 2026-09-19 the five flats read `(_CFG.pcf || {}).closures`, which is `undefined`,
and fell back to `[]`. **`SHOP_CLOSURES` was empty on brochure, postcard, greeting card,
letterhead and sticker for the whole life of those files**, which silently disabled the
two places that did handle closures correctly — the DatePicker's greying-out and the
last-line guard in `quotedDeliveryYMD`. Independently, `getShopToday`,
`addBusinessDays` and `businessDaysBetween` inlined a bare weekend test instead of
calling `isBusinessDay`, so even a populated list would have been ignored by the
arithmetic. Either bug alone would have hidden the other.

Christmas Day was a selectable, quotable, orderable delivery date on those five.
Turnaround ran short by a day per holiday in the window, rush was **undercharged** (a
fatter denominator in `freeDeliveryBizDays / bizDaysToDate`), and `tooSoon` failed to
trip — so the calculator accepted deadlines the shop cannot meet.

**The general lesson, which is the reason this section exists:** these eight files are
copies, so a fix lands in one and not the others and nothing complains. It was found by
extracting every named function from all eight, normalising whitespace and hashing —
38 functions are shared by 6+ files and 19 had drifted. That sweep is worth re-running
after any change to shared machinery. `tools-closure-engine-test.mjs` is the gate.

## The flats printed the screen preview

Brochure, postcard, letterhead, greeting card and sticker rendered an uploaded PDF once,
at upload, with pdf.js at `scale: 2` — 144 DPI, JPEG q0.85 — for the on-screen proof, and
`generateApprovalPackage()` then decoded that JPEG and drew it up onto its 300 DPI canvas,
on a fractional offset that resampled the sheet a second time. The manifest said "300 DPI"
because a constant said 300. Perfect bound and coupon book, which the flats' generator was
copied from, render the page at `DPI / 72` and never had this. It ran from 2026-04-19 until
2026-09-21, when a customer's QR code (order 87171, 0.013″ modules — under 2 px at 144 DPI)
would not scan off the printed brochure.

Now `ppsPrintSourceCanvas()` renders each PDF side again from its own bytes at the print
DPI inside the generator, places it on whole pixels, and the manifest names the source per
side (`print source: pdf page 1 rendered at 300 DPI`). The five flats still have no raw
(vector) path — every flat order ships a raster print file, now genuinely at 300 DPI.
`tools-flat-print-dpi-test.mjs` is the gate; it measures the print file, not the constant.
Same lesson as the closures section above: the flats are copies, and a copy can drop the
one line that matters. See `docs/PROOFER_BRIEF.md` §9.5.

**The booklets were then measured the same way rather than trusted**
(`tools-book-print-dpi-test.mjs`), and two more things fell out on the same day. All three
placed the 300 DPI source at `(canvasW - drawW) / 2`, a fractional offset, so Canvas
resampled every pixel of every rasterised page (20% mid-grey over a QR that should have
none; 0% once placed on whole pixels — the crop-at-100% case is now a 1:1 copy). And
perfect bound + coupon book chose the PDF page to re-render as `i + 1`, the display index:
reconciliation moves the back cover to the last book page, so it pointed past the PDF and
the back cover was printed from its 108 DPI thumbnail (50% mid-grey), and a slot upload or
a shifted page would have printed the WRONG page. They now carry `srcPdfPage` from
extraction and render by it, the fix the saddle took on 2026-08-24 and the copies never
received. Rule that follows from all of it: **a resolution or DPI claim anywhere in this
repo is unverified until a test has decoded the shipped file.**

## Junctures: priced → placed → printed (2026-09-27)

A sweep of every point a job passes between the quote and the press, asking at each one
"what could go through wrong here without anyone being told". What it found, all fixed and
each gated by a test first run against the live code, where it failed:

- **A setting could stop every checkout.** `pps_get_closures()` passed a closures value saved
  as text straight to `in_array()`, which throws; a blank or mistyped shop timezone
  ("Arizona") threw in `new DateTimeZone()`. Both on every calculator line at checkout. Now
  `pps_get_closures()` always returns a list of strings and `pps_shop_timezone()` falls back
  to Phoenix. **Thanksgiving** was "11-28"/"11-29" in every fallback list, which misses it in
  2026 (26th/27th) and most years; it is now computed (fourth Thursday + Friday) in the PHP
  fallback and all eight calculators — and, since 2026-09-29, in the admin default
  (`pps_default_closures()`), which the 2026-09-27 fix missed. The admin closures list is un-versioned — check it holds
  the right Thanksgiving each year.
- **`isBusinessDay` tested dated closures against the UTC date** (`toISOString()`), so east
  of UTC — and after 5pm in Phoenix for dates carrying a time — a "YYYY-MM-DD" closure was
  checked against the wrong day. Local date now.
- **A delivery date the shop could no longer meet was dropped in silence.** The tab sat open
  past the cutoff, or the job grew, and the order went through at the free-delivery date with
  `requestedBizDays` still the too-short count. Now the picker says so and Add to Order stops.
  The quote also **re-runs when the shop day moves** (a 60 s check of `getShopToday()`), so a
  tab left open overnight no longer submits yesterday's dates.
- **A cart paid on a later day is re-quoted, never refused** (owner decisions 2026-09-27 and
  2026-09-29 — "it is vital that customers not be blocked during checkout"). Every calculator
  stamps `quotedOn` (the shop day its quote was computed from, `sh.shopTodayYMD`) into the
  metadata; `pps_requote_cart()` measures each line against today. Still inside the free
  window: only the production dates move. A **free-delivery line that slipped** keeps its
  price and its date moves out to the new free-delivery date. A **rush line that slipped**
  keeps its date and is re-priced by the calculator's rule,
  `rush = baseTotal × free ÷ daysLeft − baseTotal` (only when `pps_price − pps_rush` agrees
  with `baseTotal`; otherwise it keeps its price). A rush date that can no longer be made
  moves to the earliest date that can. A line from a build without `quotedOn` is only moved
  if its date can no longer be made. The cutoff hour is ignored on the server. Recorded in
  `docs/MASTER_PRICING_LOGIC.md` under "Rush re-quote on a late cart".

  **The first version (2026-09-27) was wrong for the block checkout, which is every checkout
  on this site**, and the second pass is the reason to read this before touching it. It ran
  on `woocommerce_check_cart_items`; the Store API reaches that hook only AFTER it has
  calculated totals, so the checkout page showed yesterday's total and Place Order charged
  today's, silently. Its "refuse" branches told the customer to "open it with Edit", a link
  the block checkout does not have, so those carts could not be paid at all. It only ever
  showed the first of several messages, detected Place Order by URL (missing
  `?rest_route=` and counting a checkout PUT), and never logged a refusal. Now:
  - It runs in `woocommerce_before_calculate_totals` at priority 10, ahead of the price hook
    (20), so every total computed — page, preload, charge — already carries it.
  - The customer is told on the line ("Quote updated: …") in the cart, checkout, receipt and
    Job Ticket, plus a notice on the classic cart page.
  - A change first made where no cart was on screen (the Place Order request itself, a
    checkout PUT, a mini-cart read on a product page) stops that ONE payment attempt with one
    message naming every change and the new total, via `woocommerce_store_api_cart_errors`
    (classic: an error notice). The change is saved first and a transient allows one stop per
    customer per day. Place Order is recognised from WordPress's matched REST route
    (`rest_request_before_callbacks`), never the URL.
  - Block-checkout refusals are recorded to `pps_checkout_refusals` from `rest_post_dispatch`
    (the classic `woocommerce_after_checkout_validation` never fires there, so no refusal on
    this site had ever been logged). Card declines and the one-time stop are left out.
  - An order paid on a later day through order-pay gets a note if a date can no longer be made.
  - The classic cart page reloads itself when the shop's day turns over, so its express-pay
    buttons never carry yesterday's amount.
  `tools-requote-storeapi-test.php` replays the real request sequence (page preload → PUT →
  Place Order → 409 → Place Order) and checks that the amount charged is the last total shown
  and that the order goes through by the second press; the 2026-09-27 code fails 17 of 28.
- **Four more ways a cart could not be paid, from the same audit (2026-09-29).** A cart line
  saved before 2026-09-27 with two identical jobs merged at quantity 2 was refused by the block
  checkout on every attempt ("too many in the cart"; it has no quantity control) — it is now
  split back into one line per job on load, same jobs and total. A legacy reorder of a product
  now in the registry was cut by sold-individually to 1 × the per-unit price — it is now one
  line priced as the whole job with "Quantity: N" in the cart and on the order. Editing a cart
  line dropped the street address, so the customer retyped it before Add to Order worked — the
  edit payload (page body, never a URL) now carries `shipAddr`, and a reorder link's ZIP is
  kept. WooCommerce's own "Order again" emptied the cart and re-added nothing for calculator
  orders — its button is hidden for them and the handler refuses them without touching the cart.
- **A two-sided flat could go to production with one side's artwork, and nobody was told**
  (order 87285, 2026-09-28: a 4-panel accordion menu; Drive received
  `…-Menu-Front-….jpg` and nothing else, and no Drive-missing note, because the order itself
  only ever listed the one file). Replayed on the build live that day: front on the drop
  zone and back on its slot, or both dragged together, both arrive — but a front alone went
  straight through, and an image the browser could not open was taken as the back with no
  word. Which of those Ivan hit cannot be recovered; the calculator kept no trace. Now, on
  all four two-sided flats: Add to Order asks ("prints on BOTH sides, but only one side has
  artwork" — OK prints it blank, Cancel goes back), the answer rides as `backBlank` and a
  "Second side" ticket line; an unreadable image is named and not taken
  (`ppsUnreadableImageMsg`). On the server, `pps_one_side_missing()` (two-sided flat, "upload
  art", one customer image, no `backBlank`) puts "Second side: NOT RECEIVED" on the Job
  Ticket, an `ARTWORK:` order note, and a "Two-sided job with artwork for one side only"
  section in the daily email — judged from the order's files, so older orders like 87285
  are listed too. Gates: `tools-multi-file-upload-test.mjs` (the live brochure fails the 4
  new checks), `tools-server-junctures-test.php`, `tools-job-health-test.php`.
- **ZIP+4 without a dash** (found 2026-09-29): "85001 1234" and autofill's "850011234" were
  refused as "add a 5-digit ZIP code" by the four-digit check above, in all eight calculators
  and on the server. `ppsFmtZip()` writes nine digits back as `85001-1234` (ship and proof
  ZIP fields) and every ZIP check accepts `#####`, `#####-####` and `##### ####`.
- **The admin's chip editor saved "12-25" as the number 12** (`parseFloat` on every chip),
  so any save of PPS Config left a closures list of bare months that matched no day. The
  editor now keeps anything that is not a plain number as text; `pps_get_closures()` treats a
  list with no valid `MM-DD`/`YYYY-MM-DD` entry as the default holidays, and the calculators
  are given that cleaned list rather than the raw setting. The admin default computes
  Thanksgiving. **Check the live closures list** after the next config save.
- **Military addresses (APO/FPO/DPO)** are not orderable online (owner decision 2026-09-27):
  USPS is the only carrier that delivers them and none of our dates mean anything there.
  `ppsIsMilitaryAddress()` (ZIP 090–098 / 340 / 962–966, state AA/AE/AP, or APO/FPO/DPO as
  the city) stops Add to Order with a contact-us message; add to cart refuses the same.
- **One staple under 3.5″** (owner 2026-09-27): saddle stitch never prices or prints two
  staples on a binding edge under `PCF.one_staple_max_edge` (Production tab, "1-Staple Only
  Below", default 3.5); the control shows "Single Staple" with the reason beneath it.
- **ZIP.** A four-digit ZIP (a New England ZIP that lost its leading zero) passed the
  calculator and was refused by the server after the artwork had uploaded. The shipping gate
  now names it ("did you mean 02134?"); the server refuses the same shape at add to cart.
- **What production reads.** PPS-Spec read only booklet keys, so every flat reached Missive as
  `0qty | 0pg | INSIDE: /Color` — it now names quantity, sides, paper and colour per side
  (built by `pps_build_spec()`, lifted out of the line-item hook so it can be tested). A `|`
  in a job name split the spec. `strip_tags()` ate anything the customer typed between `<`
  and `>`, and a newline in Special Instructions broke the Job Ticket's one-line-per-fact
  layout: `pps_clean_text()` keeps the text and flattens the line. Every proof-free order
  said "Self-approved online", including "email art after order" (nothing received), Canva
  and the design services — art status now follows the artwork option. Perfect bound's
  **mixed colour** reached the ticket as "Full Color"; custom books did not say which **edge
  binds**; folded flats did not say which edge the panels divide; perforations did not say
  where; "pages needing edits" and the greeting card's **"score only — ship flat"** reached
  nowhere a person reads. The delivery-date guard now moves the Job Ticket's Delivery line
  when it moves the date, and the paper report stops calling factory sticker labels "in
  stock" (their `val` collides with the cardstock list).
- **Cart and order.** A second identical job merged into the first line and a cart quantity
  could multiply a quoted job — each add is now its own line (`pps_uid`) and calculator
  products are sold individually. An edit whose new line landed on the old key deleted
  itself. The calculator's ship-to was re-applied on every status change, over staff
  corrections — once now. Refusals raised as WooCommerce notices (not `WP_Error`) were
  missing from `pps_checkout_refusals`. "Print File Check" reached customers' receipts.
- **Uploads.** A JPEG named `.png` (phones do this) was refused by the magic-byte check; it is
  now accepted and stored under its real type. A PDF with a few bytes before `%PDF-` is
  accepted, as every reader does.

- **What arrives from outside the form** — a share link, a reorder or cart edit, a product
  default, the injected config — was trusted. `calculate()` returned an *empty* error list
  for "no valid sets", and the Panel draws a total whenever the list is empty, so 0 + 0
  Mixed pages on perfect bound, or `?qty=-5` on any booklet, unmounted the calculator.
  Page counts were never checked where they entered: perfect bound opened at 4 pages (the
  minimum is 8), saddle took 10, Mixed mode took 9 or 700, and `?pages=2000` hung the tab,
  while the Pages select showed "8 Pages". Each booklet now has `ppsSnapPages()` at every
  entry point and `ppsPagesError()` inside `calculate()`; an unknown size label is refused
  instead of priced as the first preset; `_cfgList()` treats an option list injected as
  `[]` as missing; the flats refuse a NaN quantity (`!(qty >= 1)`). An edited **mixed-colour**
  perfect-bound or coupon book came back full colour (the restore dropped the per-set split,
  then `insideColor` overwrote it), and an edited **hardcopy proof** lost its separate proof
  address, so the proof went to the order's ship-to. A blank proof address now stops Add to
  Order instead of surfacing in the next morning's digest. Unverified and for the owner:
  booklets price custom sizes down to 2″ × 2″ — confirm the stitcher's and binder's minimums.

Gates: `tools-order-junctures-test.mjs` (browser, all eight — ZIP, date gate, re-quote, proof address; the
live builds fail 56 of 64), `tools-order-inputs-test.mjs` (browser, all eight; the
live builds fail 32 of 33), `tools-server-junctures-test.php`, `tools-upload-endpoint-test.php`,
and new checks in `tools-job-ticket-test.mjs`, `tools-closure-engine-test.mjs` and
`tools-delivery-date-guard-test.php`. Several take `PPS_DIST` / `PPS_CALC_PHP` /
`PPS_PAPER_PHP` / `PPS_JUNCTURE_PAGES` to point at the pre-fix copies.

## Quantity table vs. the chosen date (2026-11-09)

Owner report: on the saddle form, with Nov 12 chosen the 1,000+ rows showed standard prices, with
Nov 13 rush prices. The quantity table prices other quantities for the chosen date only when the
current quantity is rush (`projNeedBy`). A quantity that cannot make that date at all comes back
from `calculate()` as `tooSoon` with no rush charge, and the table showed that as the plain
standard price — the date the bigger job could NOT be made looked cheapest. Reproduced on the live
saddle (16 pp, 25 copies, Nov 12: 5,000 at $4,815.87 standard; earliest really Nov 17) and the live
brochure (11×25.5 trifold, Nov 11: 5,000 at $3,923.11, Nov 12: $7,061.60 rush). The ORDER price was
never wrong: switching to such a quantity stops Add to Order ("We can no longer deliver by this date").

Fix (owner chose "only fix the impossible rows"): such a row reads "Not available by your date —
earliest <date>" instead of a price, is left out of the copied table, and every other row is
unchanged. When the current quantity is NOT rush the table still drops the date and shows standard
prices for every quantity — by design, left as is. All eight calculators. Shipped as the LIVE builds
(saddle `5b7fffb`, the other seven `482509f`) patched by `tools-rush-table-patch.py` — the compiled
text, four anchored edits, each asserted unique — and kept in `releases/2026-11-09-rush-table/`; the
branch mirrors got the same patch. **The JSX source on `claude/design-it-online` still needs it**:
in the projections row builder, `if (projNeedBy && pr?.shipping?.tooSoon) return {qty:q, total:null,
perUnit:null, current:false, notBy:pr.shipping.earliestDate};` before the error check; the table body
and its "show more" count filter `p.total!==null || p.notBy`; and the body renders a notBy row as the
quantity plus one cell (colSpan 2) with that sentence. `tools-rush-table-page.mjs` drives a build in
Chromium on a fixed clock; run it against the live and the patched file and diff the rows.

## Add-on days sit on top of the minimum (2026-11-10)

Owner report: "on the letterhead page the 80lb opaque text is not adding to the turnaround
time". Every calculator computed `days = max(minimum, print days + paper + add-ons)`, so on a
small run (print days 0, live minimum 2) a 2-day factory paper — or any add-on up to the minimum —
vanished; the "paper lead time" note still showed. Owner: "paper lead time should be atop the
minimum, other addons are outside the minimum as well". Now `max(minimum, print days) + paper +
add-ons` on all eight; perfect binding labour stays with the print days (it is the product, not an
option). Rules and rollback: `docs/MASTER_PRICING_LOGIC.md` "The minimum floors the print days
only". Shipped as the live builds (`releases/2026-11-09-rush-table/`) patched by
`tools-addon-days-patch.py` (one anchored edit per file; the saddle's debug `minimumApplied` now
compares the print days) into `releases/2026-11-10-addon-days/`, branch mirrors the same;
`tools-addon-days-test.mjs` runs both builds in Chromium (in-stock paper unchanged everywhere,
small factory-paper jobs exactly +2, large runs unchanged). **The JSX source on
`claude/design-it-online` still needs the same edit** (the `const days=` line of each calculate()).
Also seen, not changed: the saddle reads paper days as `floor(val)` and ignores an injected
`days`, unlike the other seven; the letterhead's paper list is the calculator's built-in one
(no `letterhead_papers` is injected), so paper lead days there are not editable in PPS Config.

## Shared Components (in each calculator HTML)
- `PCF` — pricing constants object, overridable via PPS_CONFIG.calc
- `calculate()` — pricing engine (different per product type)
- `Panel` — price/qty/availability display (desktop sidebar + mobile compact)
- `Sel`, `Pil`, `TxtNum`, `Sec` — form components matching Astra theme style
- `TurnBadge` — turnaround impact badges (magenta, "+N days")
- `RichTip` — media-rich tooltips (text/image/video/youtube), reads from PPS_CONFIG.tips via tipKey
- `InfoTip` — simple text tooltips (legacy, still used in proof modal)
- `DatePicker` — custom calendar with rush zone coloring
- `FitToggle` — art transform controls (Crop/Fill/Fit/Stretch/Scale/Rotate 90°)
- `DebugPanel` — calculation breakdown with turnaround/shipping/SEO schema debug
- Zone map (1000 entries) embedded inline, overridden by PHP
- `PAPER_DESC` + `paperInv` + `PaperNote` — paper descriptions, inventory blue-dot, and legend. **Fallbacks only**: the runtime source of truth is `pps_paper_meta_defaults()`/`pps_paper_enrich()` in `pps-config-admin.php`, which injects `desc`/`days`/`inv` onto every paper row in `PPS_CONFIG.calc` and feeds the category wizard + `[pps_cat_papers]` cards from the same rows. Copy changes touch `docs/PAPER_CATALOG.md`, `pps_paper_meta_defaults()`, the calculators' embedded maps, and `pps_default_tooltips()` in the same commit (see docs/PAPER_CATALOG.md for the full chain).

## Saddle Stitch Calculator (calc-preview-test.html)
- **Status:** Most complete. Full proof/preview system.
- **Pricing:** Saddle stitch binding, stitching labor, two-staple auto/opt-in
- **Proof modal:** Bleed/trim/safety/spine guides, magnifier with guides, hi-res 300 DPI render
- **Preview modal:** 3D closed book + open spread views with drag-to-rotate
- **Art transforms:** Crop/Fill/Fit/Stretch/Scale/Rotate with approval package generation (4 deliverables: raw file, print-ready PDF, preview JPEGs with guides, manipulation manifest)
- **Sets:** Mothballed (internal logic preserved, UI commented out)
- **Single composition engine (2026-08-24, phase 1 of proof parity):** `composePageCanvas()` is the ONLY place page composition math lives — proof modal, magnifier lens, grid view, thumbnails, 3D preview, print-ready PDF and preview JPEGs all take their pixels from it; screen and print differ only in the `dpi` argument, so CSS can never make the proof disagree with the print (the 87032 class of bug). If composition needs to change, change that one function. Approval is bound to `SHA-256` of the print-ready bytes: manifest records it, order line item carries `_pps_proof_hash`, and the imposition tool hashes what it downloads from Drive and refuses to impose on mismatch (bulk never overrides; the interactive override tick flags the output filename `_UNAPPROVED`). Flagged preflight checks (warn/fail) must be explicitly acknowledged before Approve unlocks, and the acknowledgment is recorded in the manifest. **Regression gates:** `tools-parity-saddle.mjs` + `tools-parity-extended.mjs` + `tools-parity-findings.mjs` (setup in the first one's header) — run all three, themed, after any change to proof/composition/PDF code. **Invariants the 2026-08-24 adversarial audit added:** pages carry `srcPdfPage` and the composition engine's vector branch renders by it, never by display index (slot replacements and reconciled page orders would otherwise print wrong pages); the raw-file skip path requires no transforms AND no reconciliation AND no slot files; `skippedGeneration` reports the branch actually taken; every approval-voiding path revokes the PARENT's `artFiles.approved` via `emitArtwork`/`revokeApproval` (transforms, spec changes, Review button, slot changes, artwork-option switch, mid-generation changes); `pps_proof_hash` posts only when `proofHashOf` names a successfully-uploaded deliverable; **the approval gate applies only to `proof === 0`** (manual/hardcopy proofs are staff-approved — gating them blocked paid-proofing uploads on all 8 calculators). **Hidden layers (2026-08-25):** `ppsAnalyzePdfRisks()` in all 8 calculators reports optional-content groups switched OFF in an uploaded PDF (pdf.js honours the off state so proof and print agree, but a downstream engine that drops `/OCProperties` would print them — bit the imposition tool once); on the saddle it is also a warn-level preflight check, so it trips the acknowledgment gate and is recorded in the manifest (`tools-parity-layers.mjs` is the regression test). Other 7 calculators still composite the proof in CSS — porting them is the remaining proof-parity work.

## Perfect Bound Calculator (calc-perfect-bound.html)
- **Status:** Pricing engine complete. Proof/preview inherited from saddle stitch.
- **Pricing:** Perfect binding (2-up/1-up), 3 finishing cuts, outfold, perforation (GW machine)
- **Unique:** Mixed color per-set (Full Color/Greyscale/Mixed with color+BW page inputs), two-branch logarithmic discount curve, $40 base rate
- **Spine:** Calculated from page count (visible in 3D preview)

## Brochure Calculator (calc-brochure.html)
- **Status:** Pricing engine complete. 3D fold preview integrated.
- **Pricing:** 9 fold types, folding labor, 3 difficult fold surcharge tiers, coating with sides option
- **SheetPreview:** Front/back upload slots, PDF auto-extraction (page 1=front, page 2=back)
- **Proof modal:** Bleed/trim/safety + fold line overlays, FitToggle art transforms
- **Preview modal:** Proven 3D CSS fold renderer (7 fold types from brochure-fold-previewer.html), view step buttons, anti-clipping translateZ math
- **Template:** jsPDF with drawDashedLine/drawDashedRect, grey bleed zone, fold lines

## Imposition Tool (imposition-tool.html + pps-imposition.php)
- **Engine runs entirely in the browser** (pdf-lib) — no Python, no server-side PDF work. `window.__ppsImpose` exposes the engine for headless tests/console debugging.
- `flatGrid`/`flatImp`/`stickerImp` are **verbatim ports of the calculators' imp functions** — if a calculator's imp math ever changes, update the tool's copy in the same commit (parity is the core invariant: production must place exactly what pricing promised).
- v1 scope: flat calcs (brochure/postcard/letterhead/greeting-card) + stickers (step-and-repeat, 1–2 sides) **and saddle stitch booklets** (printer-spread signature pagination, spine gets no bleed, auto-tumble per press flip edge, cover slug-labelled; saddle preset imp table embedded — authoritative over calcCustomImp). Perfect-bound/coupon refuse cleanly (v2). No creep compensation yet.
- Known pricing quirk: custom long-narrow flats (long edge ~9.5–12.5″, small short edge) can price an imp that can't physically fit 2-across on 18.5″ usable; tool refuses unless the operator ticks "allow best physical fit" (result is flagged MISMATCH in UI + slug). Details in `docs/IMPOSITION_TOOL.md`.
- Output: `IMPOSED_Order-<id>_<job>_<trim>_<imp>up_<sheet>.pdf` filed into the same Drive order folder; the admin queue shows an IMPOSED badge when one exists.

## Proofing — two surfaces, one of them dark

> **`docs/PROOFER_BRIEF.md` is the handover document for all proofing work.** It carries
> the full picture: file inventory, how to run the eleven suites (ten live), the old modal's origin and
> vulnerabilities, the new proofer's design decisions, a modal→proofer feature-parity
> checklist, the plan for adapting it from saddle to all eight products, the invariants,
> and the case studies. Read it before touching `proof-ui-draft.html`, any proof modal,
> or anything named `tools-proof-*`. The section below is the summary; the brief is the
> detail.

There are currently **two** proof UIs, and which one a customer sees is a config
value, not a code path you can read off the file.

- **The built-in modal** in each calculator. This is what every site uses today.
- **`proof-ui-draft.html`**, the reorganised surface. Wired to the saddle
  calculator, off unless **PPS Config → Production → New Proof URL**
  (`PCF.proof_url`) is set to its same-origin uploads URL. Blank is off.

The switch is an admin knob rather than a constant because production's
`pps-calculators.php` is far enough ahead of git that adding a `PPS_CONFIG` key
there would mean surgery on a file that cannot be safely redeployed.

### Why it is framed rather than ported

`ppsOpenProof()` opens it in a same-origin iframe. Three reasons, in the order
they cost you:

1. Approval has a failure that was never root-caused — on 2026-08-12 a real
   multi-page PDF with an orientation mismatch took the whole calculator down.
   A frame boundary makes the worst case a broken proof, not a customer on a
   blank product page mid-order.
2. The calculators load pdf.js 4.10.38 as ESM; the proofer pins 3.11.174 UMD.
   Both claim `window.pdfjsLib`. In one document, one of them loses.
3. The proofer's suites keep testing the artifact that ships, not a port of it.

### The handshake

Same-origin only — these messages carry the customer's artwork and the hash
their approval is bound to. In: `window.PPS_PROOF_JOB` before load, or a posted
`pps-proof:job` after it. Out: `ready`, `error`, `approved`, `approve-failed`,
`escape`, `close`. The host owns everything after approval — upload, order
metadata, cart. The proofer never uploads anything itself.

`ppsProofFilesToOrder()` is the only place the proofer's human file names become
the pipeline's (`PRINT_READY.pdf` → `<base>_print-ready.pdf`, and so on). **The
manifest is the approval marker, not the print-ready PDF** — art needing no
transforms legitimately produces no PDF.

### Not finished — do not enable the knob until these are closed

- ~~The approval checkpoint is missing.~~ **Closed 2026-09-08.** Approve now
  requires a second, explicit acknowledgment whenever anything is flagged, and
  the responsibility sentence sits with the button — it appears nowhere else on
  the page, so do not remove it on small screens. The gate reads `jobFlags()`,
  which scans **every page plus the file-level preflight**, not the page on
  screen: a clean cover in front of you says nothing about page 5. The
  acknowledgment is recorded in the manifest.
- ~~The escape hatch tells nobody.~~ **Closed 2026-09-13.** The calculator posts
  `pps_prepress_review`; PHP stores it as staff-visible `PPS-Prepress-Review`
  item meta (internal-only, off the customer's copy), turns the spec's proof
  token into `PREPRESS-REVIEW` instead of `SelfApproved`, raises an order note
  saying the artwork is NOT approved, and **drops any `pps_proof_hash`** so an
  unapproved job cannot look approved to the imposition tool.
  `tools-prepress-flag-test.mjs` is the gate.
- ~~Per-slot uploads never reach it.~~ **Closed 2026-09-13.** The job message
  carries `slots: [{ page, file }]` alongside `files`; the proofer applies them
  after the whole-file sequence (so a per-page choice wins where both cover a
  page) and ignores a page outside the book. `loadArt`/`loadArtSequence` are now
  genuinely sequential — they used to fire and forget, which is why a second
  batch could not be layered on the first. The slot files also ride to the order
  named `page_NNN_<name>`. `tools-proof-slots-test.mjs` is the gate.
- ~~Unsupplied pages were filled with the demo booklet.~~ **Closed 2026-09-13**
  (found on staging). `SRCget()` drew the prototype's fake Capoeira programme on
  any page with no upload — and `buildPackage()` renders every page into
  PRINT_READY.pdf, so the approval hash bound to it and the press would have
  printed it. `applyJob()` now sets `MODEL.hosted`, and a hosted job gets a white
  page plus one error-level `noart` finding per empty page (which trips the
  acknowledgment gate) and a BLANK PAGES section in the manifest. Standalone
  keeps the placeholder — without it there is nothing to look at.
  `tools-proof-blank-pages-test.mjs` is the gate.
- ~~Approve went silent for tens of seconds.~~ **Closed 2026-09-13.** It renders
  every page at 300 DPI, encodes a JPEG each, assembles a PDF and then does the
  previews, nearly all of it blocking the main thread; the button said
  PREPARING… and the page stopped responding, which reads as a crash. There is
  now a determinate bar, the stage in words, and the percentage on the button —
  and, the half that is easy to forget, **a yielded frame before each long block
  so the readout actually paints**. A failure names the step it stopped at, in
  the message and in `pps-proof:approve-failed`.
  `tools-proof-progress-test.mjs` is the gate.
- ~~The ordered-size check warned on every correct file.~~ **Closed 2026-09-13.**
  A print file with bleed is trim + 2 × bleed and usually carries no TrimBox, so
  measuring the page against the trim alone called every good file wrong — and
  this check feeds the acknowledgment gate, so it was training people to tick
  past the one gate between artwork and a press. The no-TrimBox branch it
  already had could never run: pdf-lib answers `getTrimBox()` with the MediaBox
  when the file has none, so a declared trim has to be read as one that DIFFERS
  from the page. `tools-proof-size-check-test.mjs` is the gate.
- **A no-bleed file raises nothing in the PROOFER.** The calculator catches it
  ("Artwork has content at edges but no bleed area") and that is where the
  customer is told. Inside the proofer the default crop behaviour scales the art
  to fill the bleed, so the geometric bleed check cannot fire — it only catches
  art that is letterboxed. What the customer sees instead is the consequence:
  type warnings near the trim. Worth closing with the "I don't have bleeds"
  answer below rather than another geometric check.
- **Only the saddle calculator is wired.** The other seven still use the modal.
- **The knob exists on staging, not on production.** Staging runs the
  `pps-config-admin.php` that added `proof_url` (118,443 bytes, deployed
  2026-09-13), so **PPS Config → Production → New Proof URL** is live there,
  blank. Production runs the commit before it (117,942 bytes, 2026-09-06) and
  has no field. Turning the proofer on in production means deploying that file
  first, then setting the field by hand — it is not something to write into
  `pps_calc_config` from here, because that option carries live credentials.
  Do not set it anywhere until the brief's §7.0, §7.4 and §7.6 are closed.
- The "I don't have bleeds" answer reaches neither surface; both detect bleed
  from the art and ignore the selection.

## PHP Plugin Key Features
- **Presets** (`wp_options['pps_presets']`): each row publishes a public URL at `/{slug}/` (root-level, no prefix) that renders the appropriate calculator with `PPS_CONFIG.defaults` populated. Individual rewrite rules are registered per preset slug (not a wildcard). Routing via `pps_preset` query var; virtual `WP_Post` injected via `the_posts`; calculator HTML rendered via `the_content` filter. Cart line items capture `_pps_preset_slug` for analytics. Preset CRUD lives in pps-presets-admin.php. All URL redirects (e.g. old `/booklets/*` paths) are managed in Rank Math, never in PHP or .htaccess.
- **Per-preset SEO**: when on a preset URL, plugin emits per-preset `<title>`, meta description, canonical, robots, OG (5 tags), Twitter Card (4 tags), Product/BreadcrumbList/LocalBusiness/FAQ/WebApplication JSON-LD, plus a noscript fallback in the footer. Dedupe filters at priority 999 force Yoast / Rank Math output to match (covers `wpseo_title|metadesc|canonical|robots|opengraph_*|twitter_*` and `rank_math/frontend/title|description|canonical|robots`).
- **Schema overrides per preset** (three tiers): Tier 1 simple field overrides (meta_title, meta_description, og_image, schema_name, schema_sku, breadcrumb_label); Tier 2 per-block JSON-LD wholesale replacement (product, breadcrumb, localbusiness, faq, webapp); Tier 3 arbitrary additional JSON-LD blocks. Override-derived emission uses `JSON_HEX_TAG` to escape `<` and `>` for script-tag-breakout protection. Per-preset FAQ override available alongside calc-type defaults.
- **Sitemaps**: `PPS_Presets_Sitemap_Provider` registered with WP core sitemaps; when Yoast active, `wpseo_sitemap_index` filter adds `/pps-presets-sitemap.xml` reference; when Rank Math active, `rank_math/sitemap/index/entries` filter does the same. Custom XML at `/pps-presets-sitemap.xml` is the single source of truth.
- SEO: suppresses WooCommerce/Yoast/Rank Math/AIOSEO/SEOPress Product schemas on calculator pages AND preset URLs (via `pps_is_calculator_owned_url()`), injects own Product+LocalBusiness+FAQ+WebApp+BreadcrumbList schemas via `pps_emit_*_schema()` helpers (parameterized)
- LocalBusiness `aggregateRating` populated from Google Business Profile rating mirrored manually in the SEO admin tab (`seo.gbp_rating_value`, `seo.gbp_review_count`, `seo.gbp_url`); only emitted when both rating and review count are valid (rating in (0, 5], count > 0).
- FAQ schema is calc-type-aware (saddle/perfect-bound/brochure/coupon). Defaults live in `pps_default_faqs()`; admin overrides stored in `wp_options['pps_faqs']` keyed by calc type. Calc types with no defaults and no saved entries emit no FAQ `<script>` (better than emitting wrong-calc FAQs).
- Noscript fallback with static content for crawlers (calculator product pages AND preset URLs — preset version pulls title + description + spec table from the preset row)
- llms.txt endpoint at /llms.txt for AI search engines, with a "## Presets" section listing every preset URL + description
- **Public contact email is Office@, never admin_email** (owner 2026-10-27: "use office"). WordPress's admin email is the owner's PERSONAL inbox, and it was printed in the LocalBusiness schema (`seo.email` was the fallback-to-admin path), both noscript fallbacks (product + preset) and /llms.txt on every calculator page. All four now read `pps_public_contact_email()` (`PPS_PUBLIC_CONTACT_EMAIL`, default `Office@priorityprintservice.com`); a saved `seo.email` is no longer trusted for output. admin_email stays as a mail RECIPIENT only (two fallbacks) and for WordPress's own mail. **Since 2026-11-12 admin_email itself is office@priorityprintservice.com** (owner: a customer's email-change notice told them to contact the Site Administrator at the personal Gmail) — set with `new_admin_email` to match, so WordPress shows no pending change; the owner's personal address is no longer the site administrator email. Never print `get_option('admin_email')` on a public page. `tools-public-email-test.php` is the gate; the live crawl after deploy found the address nowhere.
- Order meta: PPS-Spec (pipe-delimited spec string) and PPS-Production-Start for Missive parsing
- **Mixed self-cover books say so (2026-11-10, owner on 87921: "the mixed job needs to be remarked upon better. As-is it looks like 'bw self cover'").** A self-cover booklet whose cover prints in another colour than its inside (87921: B&W inside, full-colour cover) read as an all-B&W job everywhere: the calculators' ticket writes only "Cover: Self-cover (same stock as inside)", PPS-Spec only `SELF-COVER`, the Missive pill "B&W, self-cover". `pps_mixed_self_cover( $meta )` (booklets only; self-cover = `coverMode` same or no cover paper; insideColor ≠ coverColor) now drives: the Job Ticket's Cover line gains "· MIXED: Full Color cover, B&W inside" (server-side in `pps_job_ticket()`, no calculator rebuild); PPS-Spec reads `SELF-COVER/Color MIXED`; orders placed before keep their stored ticket but a `woocommerce_order_item_get_formatted_meta_data` filter (priority 9) adds the same note wherever the ticket is shown, once; the Missive panel's print pill reads "Inside B&W · Cover Color, self-cover" with a dark-red **MIXED COLOR** pill (`mixed` on the row). Same colour, a separate cover, or a flat: unchanged. Gates: `tools-mixed-cover-test.php` (display filter; the previous file fails it), `tools-server-junctures-test.php` (spec + ticket), `tools-missive-panel-test.php` + its page test (pill).
- **Print File Check + exceptions digest (2026-09-22).** `pps-job-health.php`, see the file table. The check is its own staff-only "Print File Check" line (it was the last line of the Job Ticket until 2026-09-27, which put a prepress measurement on customers' receipts); the digest is the daily email to the office, and it skips a pre-2026-09-26 warning that measured the raw file instead of the listed print-ready one (87272). Both exist because every defect this month was reported by a customer first.
- **Job Ticket (2026-09-22).** The first visible item meta on every order, on the admin notification, the order screen and the customer's receipt alike: every choice as words, then what only the server knows. The calculator posts `ticket` — ordered `[label, value]` pairs from `buildTicket(config, result)`, resolved from its own option tables (product, job name, quantity or sets, size with the custom inches, paper, print, binding, inside, cover, finishing, artwork option, bleed answer, proof type, proof ship-to) — and `pps_job_ticket()` appends art status (NOT APPROVED for a prepress-review order; awaiting staff proof; self-approved, hash-bound), the uploaded file names, production start, must-ship, delivery with the rush flag, the ship-to on one line and the shipment estimate. Words come from the calculator, never guessed from numbers on the server, which is how a self-cover job once read "cardstock" (87202). **The customer's copy leaves out the shop's schedule** (owner 2026-10-21: "That shouldn't be shown to the customer. Only the eta; the others are just on our copy of the receipt"): on customer emails and the customer's order pages — exactly where the internal keys are already stripped — `pps_customer_ticket()` drops the "Production start" and "Must ship by" lines from the displayed Job Ticket (plain and wpautop'd), Delivery stays; the stored ticket, the order screen, the admin email and Missive keep both. Applies to existing orders too (it filters the display). `tools-customer-ticket-test.php` is the gate. A legacy build with no `ticket` gets a block from its summary. Same commit: the three booklets now carry `proofAddrSame`/`proofAddr` in the order (the booklet-only gap behind order 87198). `tools-job-ticket-test.mjs` is the gate. Order Summary and PPS-Spec stay as they were; Missive keeps parsing PPS-Spec.
- **Add-ons (2026-09-21).** Every calculator posts `addons` in the metadata — each finishing choice as the words the customer chose ("Coating: UV Gloss (both sides)", "Perforation: 1 Perforation Line", "Outfold: …", "Magnetic Backer: …", "Enhanced Vivid Print") from `buildAddons(config)`. `pps_order_addons()` writes them as a visible **Add-ons** item meta (customer receipt, admin notification, order screen) and as parts of PPS-Spec. It used to read them out of the summary text and skip every line with a colon — meant for Inside:/Cover:/Rush:/Ship to:, it also ate the flats' "Coating: …" lines, so a coating lived only as `coating: 750` in the JSON blob. `tools-addons-meta-test.mjs` is the gate. The flats' proof modal also has **"Render at full resolution (slow to load)"**: ticked, each PDF side is rendered again at 300 DPI with a status bar and replaces the 144 DPI upload preview in the viewport and under the loupe (`tools-flat-print-dpi-test.mjs` covers it).
- Edit mode: atomic add-before-remove for cart item updates; a plain product-page visit clears a stale `pps_edit_key_<pid>` so an abandoned edit cannot delete the next ordinary add
- **Nonces (2026-09-12 ordering audit).** The page-baked nonce is tried FIRST; only a bare `-1` triggers a refresh, and the refresh asks `admin-ajax.php?action=pps_nonces` (honours the login cookie) before falling back to `GET /wp-json/pps/v1/nonces`. Never mint refresh nonces from REST for a logged-in visitor: a REST request without `X-WP-Nonce` runs as user 0, and every checkout creates an account and signs the customer in for 14 days, so the old pre-submit refresh broke uploads and add-to-cart for every returning customer. `tools-nonce-strategy-test.mjs` pins this against the compiled files.
- **Price floor** in `pps_ajax_add_to_cart` (and the standalone `pps-cart-price-floor.php`) is `min(absolute, regular_price × pct)`, as its comment always said; `max()` refused real qty-25 flat orders once regular_price began carrying the qty-10 quote. The materials floor is the one that scales with the job.
- **Preset URLs** inject `productId` (first published registry product for the calc type, or the preset row's `product_id`); the handler also resolves `pps_preset_slug` server-side. Without it every preset add-to-cart said "Invalid product or price."
- Add-to-cart refusals return the WooCommerce notice text ("Could not add to cart: …"); upload refusals name the PHP upload error instead of "No file received."
- `rocket_exclude_js` keeps WP Rocket's minifier off the extracted app script (its quote pairing loses sync on nested template literals); `pps-html-deploy.php` purges the page cache after every successful deploy — on `init`, never from the `plugins_loaded` priority-5 watcher itself: `rocket_clean_domain()` leans on functions WP Rocket only wires at priority 10, and calling it early fataled the deploying request (2026-09-12). Look for the `page-cache-purged` event in `pps_html_deploy_log_v2` after a deploy; its absence means the purge did not happen.
- Reorder: base64-encoded config in URL, restores all settings including artwork path
- Per-product defaults: "PPS Defaults" tab in WooCommerce product editor
- Tooltips: centralized in `wp_options['pps_tooltips']`, AJAX-saved (no admin tab UI in this repo), injected as PPS_CONFIG.tips
- GDrive: credentials in wp_options (not source), idempotent upload with retry, artwork path preserved for reorder

## Category page composition

A `product_cat` archive is assembled from three sources, in this render order:

1. **The term description** — hand-authored per category, stored in the database, printed
   by WooCommerce *before* the product loop. `pps-term-shortcodes.php` runs shortcodes
   inside it (`add_filter('term_description', 'do_shortcode', 11)`). Holds the
   `.pps-cat-hero` masthead markup, the optional `.pps-cat-usps` bar, the
   `[pps_cat_wizard]` guided picker, marketing prose, and `[pps_cat_attributes]`.
2. **The WooCommerce product loop** (`ul.products`) — the product cards.
3. **Plugin hooks after the loop** — `woocommerce_after_shop_loop` priority 15 emits the
   "More {Category} Options" preset lineup, priority 20 flushes the attributes section;
   `wp_footer` priority 20 emits the tooltip modal.

Intended reading order: **masthead → wizard → prose → product links → attributes → footer.**

### The attributes section renders from a hook, not where it is written

The paper / coating / turnaround / add-on blocks belong *after* the product links, but the
term description is printed *before* them. So `[pps_cat_attributes]` is a marker: on a
product-category archive it prints nothing where it sits, records its atts, and
`pps_cat_flush_attributes()` emits the section after the preset lineup. On any other page
it renders inline like a normal shortcode.

- Per-category variation rides on **shortcode atts, not term meta** — `papers="text,cover"`,
  `cover_label`, `coatings="yes"`, `addons="<calc>"`, `turnaround`, plus `*_heading`
  overrides. Config stays in the term description next to the rest of the per-category
  content instead of splitting across two un-versioned stores.
- **Section headings live in PHP** (`pps_cat_render_attributes()`), not in the term
  description. Markup echoed from a hook sits outside `.term-description`, so it would not
  pick up that scoped `h2` styling — hence the `.pps-cat-attributes` CSS rules.
- The individual `[pps_cat_papers]` / `[pps_cat_coatings]` / `[pps_cat_turnaround]` /
  `[pps_cat_addons]` shortcodes are still registered and render inline wherever they appear.
  They now delegate to `pps_cat_render_*()` functions shared with the deferred section, so
  a change to one block shows up in both paths.
- The queue is keyed by att signature and latches after it prints. Necessary because
  **the term description is expanded roughly four times per page load** (SEO plugins build
  meta/OG descriptions from it), which is exactly why the old inline attribute blocks were
  emitted ~4× and the deferred section is emitted once. Migrating a category drops ~10–15KB
  of duplicated markup from its page.

**Term descriptions are un-versioned content.** They live only in the database, so a repo
checkout does not describe what a category page actually renders — read the live term
description (`pps_woo_get_category`) before reasoning about a category's layout.

## Security (audited, 33+ bugs fixed)
- No credentials in source code (OAuth moved to wp_options)
- All POST handlers have nonce verification
- All admin functions have current_user_can checks
- REST API endpoints require is_user_logged_in
- OAuth flow has CSRF state parameter
- All user input escaped on output (esc_html, esc_url)
- Path traversal checked on artwork paths
- CSV parser bounded against DoS (max 999 ZIP prefix)
- img.onerror on all Image() constructors
- FileReader.onerror on all FileReader instances
- resp.ok check on fetch before .json() parse
- parseInt NaN validation on URL params
- Reorder type coercion (Number() on all numeric, strict boolean)
- Edit mode atomicity (add before remove)

## Server-side patches must come home the same session

**A fix that exists only on a server is not a fix. It is a countdown to the next
deploy.** This cost us the artwork-upload hardening on 2026-08-01: magic-byte
validation and an `.htaccess` execution guard were applied surgically to staging via
published insertion blocks, the blocks were deleted once applied, and the repo copy of
`pps-calculators.php` never had them. Deploying that file for an unrelated reason
silently reverted both. Nothing failed, nothing logged, and the site kept working with
its upload defences gone.

The rule, in order of preference:

1. **Change the repo first, then deploy.** This is the normal path. Surgical
   server-side edits are for emergencies only.
2. **If you must patch a server directly, merge it into the repo in the same
   session** — before you close the task, not "next time". A patch that survives only
   as a `.txt` artifact in a deleted commit is already lost.
3. **Never delete the deploy artifact until the repo carries the change**, not merely
   until the server does. "Patch complete" means merged, not applied.

### Before overwriting any file on a server

Whole-file deploys are the mechanism that destroys surgical patches, so check first:

- Compare the server file's size against the repo version, and against repo history:
  `for c in $(git log --format=%H -25 -- <file>); do ... git cat-file -s ...; done`
  A size that matches **no** commit means the server copy has been edited in place —
  stop and find out what is in it before overwriting.
- **Treat a `.bak`, `.orig` or `.prehardening` file beside a live file as a red flag.**
  It is the fingerprint of someone patching surgically. That file is the *pre*-patch
  state, so it cannot restore the patch — it only proves one happened.
- Prefer pull-based deploys (`pps_plugin_download_url` against a raw commit URL) so the
  deployed bytes are pinned to a reviewable commit, and rollback is the same call with
  a different SHA.

### Applies equally to

Anything edited outside version control and relied upon: `wp_options` values that
carry behaviour (`pps_calc_config`, the registry, the tooltips table,
`pps_uploads_retention` — the automatic uploads-cleanup policy, documented in
`docs/GO_LIVE_RUNBOOK.md` §D), one-shot
`_pps_*` helper files, and files added to `active_plugins` by hand. If it changes what
production does and it is not in the repo, it is one deploy from being undone.

### This rule is addressed to Claude, not the operator

The owner has no local terminal and does not SSH into the server. Every un-versioned
file that has ever appeared in `wp-content/plugins/pps-calculators/` was written by a
Claude session through the MCP write tools. When a future session finds one, the
question is not "who did this" — it is "which of my predecessors, and is the change
still needed". Audit found on 2026-08-01: `_pps_force_deploy.php`,
`_pps_preset_slug_fix.php`, `pps-coupon-test.php`, `pps-calculators.php.prehardening.bak`
and `pps-intake.php` — all agent-authored, none in git.

The practice that prevents it:

- **Do not write a PHP file to the server that does not exist in the repo.** Commit it
  on the working branch first, then deploy it with `pps_plugin_download_url` against a
  raw URL pinned to that commit. The deployed bytes are then reviewable and the rollback
  is the same call with an older SHA.
- **A file named to look temporary is not exempt** — `_pps_*` and "self-deletes after…"
  are what the last four looked like, and none of them ever deleted itself, because
  nothing loaded them. Naming a file disposable does not dispose of it.
- **For diagnostics, read; don't drop.** `pps_plugin_read_file`, `wp_get_option` and the
  calculator's own debug panel answer nearly everything a scratch `_pps_diag.php` would,
  and leave nothing behind for a malware scanner to flag as a backdoor.
- **A `.bak` is a patch you are about to lose.** Repo history already holds every prior
  version; a backup beside a live file only records that someone edited in place.

## Pricing changes

Before suggesting any formula change, PCF default change, or new pricing knob, read `docs/MASTER_PRICING_LOGIC.md`. It is the single source of truth for the pricing engine — strategy, applied values, rollback reference, and the patterns for adding new knobs. Pricing math lives only in the calculator HTML files; `pps-calculators.php` contains no pricing logic, only config injection.

## WCPA — parallel coexistence

PPS React calculators and the legacy WCPA plugin run side-by-side on the same WooCommerce install. They never share product IDs.

- A product appears in `pps_get_registry()['<filename>']['products']` → React calc owns it (pricing, cart, shipping/rush, Google Drive, schemas, edit specs, reorder).
- A product is NOT in the registry → WCPA (or any other addon plugin) owns it. Zero PPS code runs on its product page or its cart/order flow. All PPS cart hooks short-circuit on missing `pps_metadata` / `pps_price` keys.
- Reorders of legacy WCPA-era orders are handled by `pps_handle_single_item_reorder()` in `pps-reorder.php` with the original unit price frozen via `pps_legacy_unit_price`.
- The `_pi_*` admin-meta hider in `pps-reorder.php` is the only globally-firing PPS hook; it's defensive cleanup of WCPA's leaked-visible internal keys, not a coupling.

**WCPA's global/category forms apply by CATEGORY, so a registry product sitting in a
category WCPA targets is claimed by both systems at once.** Its checkout validation then
refuses the order — *"Addon data missing for product &lt;name&gt;"* — because the calculator
added the line by AJAX and it carries no WCPA form data. The customer sees a correct cart,
a correct price, a full specification, and a checkout that will not complete. `wcpaIgnore`
on the cart item covers WCPA's *cart* hooks; it does **not** cover this.

The per-product tick is "Exclude global forms" (post meta `wcpa_exclude_global_forms`).
It was set on five products during the 2026-07 registry migration and missed on the other
twenty-nine. The gap surfaced on **2026-09-15**, when a customer could not pay for a 9×9
booklet (product 22754) and wrote in to say so — which is the only reason we found out.
Nobody who simply gave up ever appeared in a log.

Two things now hold the line, and the second is the one that matters:

1. The meta is set on all 34 registry products, so the admin screen agrees with behaviour.
2. **`pps-calculators.php` filters `get_post_metadata` for that key and forces `1` for
   anything `pps_get_calculator_for_product()` owns.** The registry decides, not the
   database — a product added to the registry tomorrow is covered the moment it is added,
   with no tick to remember and nothing to re-do after a database refresh from production.

Adding a product to the registry therefore no longer requires touching WCPA at all.

**Product-level WCPA forms are held off the same way (2026-10-18).** WCPA decides a product
"has a form" from one cached list, the transient `wcpa_products_transient_ver_3` (never expires,
lives in the persistent object cache, rebuilt only by WCPA's own admin screens), and renders from a
per-product cache `wcpa_fields_<id>` (24 h). Its checkout check refuses with "Addon data missing"
for any product on that list whose line carries no form data. When the Armadillo product moved off
its form, deleting `_wcpa_product_meta` was not enough — both caches still named the form. So
`pps_wcpa_drop_registry_products()` filters the cached list as it is read (registry products are
dropped) and `transient_wcpa_fields_<id>` reads as a miss for every registry product. Moving a
WCPA product into the registry is now: add it to the registry, set `_virtual` yes, delete its
`_wcpa_product_meta` — nothing to clear by hand.

**The Armadillo cutover (2026-10-18), and how to undo it.** Product 35765 ("Armadillo 4-4 8p
Booklets", `/product/armadillo-12p-booklets/`) is on the saddle calculator with a contract price
list (see the contract row in the file table). Done on production: `_pps_defaults` (6.125×9.25
bound on the long edge, 8 pages, full colour, inside 80lb Matte Text `0.002`, cover 80lb Matte
Cardstock `0.02`, qty 500), `_pps_contract` (nine quantities, house wording for the papers),
`_virtual` = yes, 35765 added to `calc-preview-test.html` in `pps_calculators_registry`, and
`_wcpa_product_meta` (was `[35764]`) deleted. To put the WCPA form back: remove 35765 from the
registry, set `_virtual` no, and re-attach "IH - Armadillo Booklets" in the product's Product
Addons tab (saving there also refreshes WCPA's caches). The form (35764) and "IH - Business
Suite" (35264) are untouched. If you
ever see "Addon data missing" on a PPS product again, that filter is what to check first.

**And a refused checkout on a calculator cart is now recorded.** We cannot enumerate
every plugin that might one day claim one of our products, so the durable protection is
that the next one announces itself. `woocommerce_after_checkout_validation` at priority
99 writes the product IDs and the refusal messages to
`wp_options['pps_checkout_refusals']` (newest first, capped at 30, autoload off) and to
the PHP error log. **Read it with `wp_get_option( 'pps_checkout_refusals' )` — it is the
first place to look when someone reports "it won't let me order".** The hook only fires
on carts carrying a `pps_metadata`/`pps_price` line, and the whole body is wrapped in
try/catch: a tripwire that breaks checkout would be worse than no tripwire.
`tools-order-blockers-test.mjs` gates both guards.

**Audited 2026-09-15, the other systems that could do the same thing.** Of the plugins
whose per-product meta sits on registry products, only **WCPA** and **pi-edd** are in
`active_plugins`. The `_uni_cpo_*`, `_cpo_*`, `_nbdesigner_*`/`_nbo_*`/`_nbd*` and
`_wooclientzone_*` keys are residue from uninstalled plugins and cannot run — but they
are exactly the shape that caused this, so if one is ever reactivated, check its
per-product ownership flag against the registry before trusting an order path. pi-edd
writes a competing delivery date rather than refusing an order (see
`pps-delivery-date-guard.php`, live on both sites since 2026-09-15). `_virtual` was spot-checked across
saddle, perfect-bound, brochure, sticker and greeting-card products and holds.

**Do NOT add WCPA-active product IDs to the PPS calculator registry** — that would route them through both systems simultaneously and likely double-bill or break the cart. WCPA products should not appear on any of: `pps_get_registry()` entries, `wp_options['pps_presets']` rows, or the "PPS Defaults" product meta box. WCPA products will not use the integrated Google Drive uploads or shipping/turnaround logic by design.

**Every product assigned a PPS calculator MUST be a WooCommerce *virtual* product** (`_virtual` = `yes`, owner rule 2026-07-19). The calculator collects the shipping address itself and PPS owns shipping/turnaround; marking the product virtual keeps WooCommerce's own shipping machinery (and coexisting addon/shipping plugins) out of the cart/checkout for these items. Flipping `_virtual` is part of the registry-migration checklist — set it in the same change that adds the product ID to `pps_get_registry()`. All 34 registry products were flipped on staging 2026-07-19.

## Update pipeline (read this before changing anything on a live site)

**`docs/UPDATE_PIPELINE.md` is the operating model post-go-live.** The short
version, because it overturns the assumption the go-live left behind:

> Git is the source of truth for code. **Production** is the source of truth
> for content, config, orders and money. **Staging is a disposable test bed
> that refreshes downward from production.**

**The Cloudways staging→production push is retired for routine work.** It
replaces production's database wholesale and silently destroys every order
placed since the last pull (Gate 3, `docs/GO_LIVE_RUNBOOK.md`). It is a
rebuild tool, not a deploy tool.

Four lanes, four mechanisms:

- **Code** (plugin PHP, calculators) → git, deployed pull-based by pinned SHA
  to staging, verified, then the same SHA to production.
- **Content** (pages, term descriptions, product copy) → authored directly on
  production. Reversible, no build step, cannot break the cart.
- **DB config** (`pps_presets`, `pps_tooltips`, `pps_faqs`) → authored on
  production, or promoted **one option at a time** with
  `wp_get_option` → `wp_update_option`. **Never bulk-copy `pps_calc_config`
  between sites — it carries live credentials.**
- **Plugin/core updates** → staging first, then production. This is what
  staging is actually for.

Sequencing across lanes: **code before the content that depends on it**
(an unregistered shortcode renders as literal text on your homepage).

## Branch & Deploy

- **Pages source branch:** `pps-pricing-config` — GitHub Pages serves directly from the root of this branch. All calculator changes must be pushed here. No separate deploy step.
- **`.nojekyll` is MANDATORY** on `pps-pricing-config`. Without it, Pages runs Jekyll, which silently breaks the build because the inline JSX/Babel inside the calculator HTML contains `{{ }}` that Jekyll tries to parse as Liquid templates. Symptom: your pushes never appear on the preview URL even though the file on GitHub looks correct. **Never delete `.nojekyll`.**
- **Never write a literal `</script>` inside the `<script type="text/babel">` block** — not even inside a JS string, template literal, or JSX prop. The HTML parser scans script content byte-by-byte and closes the outer block at the first `</script>` it sees, regardless of JS quoting. Symptom is identical to the Jekyll one (build stamp updates but the page renders as a wall of source text), so it gets misdiagnosed. The canonical fix is escape it as `<\/script>` — JavaScript treats `\/` as `/` at runtime so any HTML you generate still serializes cleanly, but the HTML parser's close-tag matcher misses the backslashed form. This bit me on 2026-05-08 in the `buildPreviewHtml` template literal; if you embed HTML strings that contain `</script></body></html>` (e.g. self-contained downloadable HTML), always backslash the slash. Same rule applies for any future HTML-builder helper.
- **Calculators publish COMPILED (2026-08-10).** `node tools-compile-calcs.mjs`
  transpiles each calculator's inline JSX (`@babel/preset-react`) into `dist/`
  (gitignored) and strips the Babel Standalone include. **Publish branches and
  staging `_pending_html` deploys carry the `dist/` output** under the same
  filenames; the integration branch keeps JSX source. QA measured the
  in-browser transpile at ~5–6s of main-thread blocking per page load; compiled
  pages go interactive in ~0.2–0.4s (93–96% faster, pricing parity verified).
  Never edit a compiled file (its script block opens with a DO-NOT-EDIT
  marker) — edit the source and rebuild. The `</script>`-inside-Babel rule
  below still applies to SOURCE, and the tool refuses to emit any output that
  contains a literal close tag.
- **Getting a calculator onto production** is a separate step from Pages, and is
  not automatic. Drop the file into `wp-content/plugins/pps-calculators/_pending_html/`
  — pull-based, `pps_plugin_download_url` against a `raw.githubusercontent.com`
  URL pinned to a commit — then make any request to the site. `pps-html-deploy.php`
  copies it into `wp-content/uploads/pps-calculators/`, updates the registry
  (only `uploaded` moves on an overwrite, so product assignments survive),
  archives the source, and logs the byte count to
  `wp_options['pps_html_deploy_log_v2']`. Verify there, and against
  `pps_uploads_list_files` — not by fetching the page, which the sandbox proxy
  blocks.
- **Retention runs on deploy, and nothing else prunes.** Two directories used to
  grow without limit — the extracted scripts in uploads (about eight per release)
  and `_pending_html/_archive` (one run per deploy). Since 1.5.0 a successful
  deploy prunes both: scripts must be BOTH beyond the newest
  `PPS_HTML_DEPLOY_KEEP_SCRIPTS` (5) for their calculator AND older than
  `PPS_HTML_DEPLOY_SCRIPT_MIN_AGE` (14 days) before they go, because the page
  referencing one can outlive it in a cache; the archive keeps the newest
  `PPS_HTML_DEPLOY_KEEP_ARCHIVES` (20) dated runs. Losing a script is
  self-healing anyway — the extractor writes it back on the next uncached
  render. `tools-html-deploy-retention-test.php` is the gate.
- **A deployed calculator is not necessarily the one being served.** The plugin
  extracts the inline script to `uploads/pps-calculators/js/<name>-<md5-10>.js`
  and enqueues it by that content hash, so a new build is a new URL and the
  script itself can never go stale. The *page* embedding that URL can: WP Rocket,
  Cloudflare and Cloudways all cache it. Logged-in admins bypass those; customers
  do not. After deploying, purge, then confirm the page references the new hash.
- Do NOT push to `website` — it's unrelated to the preview.
- **Preview URLs** (served by GitHub Pages from `pps-pricing-config`):
  - https://pdevvle.github.io/priorityprintservice.com/calc-preview-test.html (saddle stitch)
  - https://pdevvle.github.io/priorityprintservice.com/calc-perfect-bound.html (perfect bound)
  - https://pdevvle.github.io/priorityprintservice.com/calc-brochure.html (brochure)
  - https://pdevvle.github.io/priorityprintservice.com/calc-coupon-book.html (coupon book)
- Each calculator has a build-stamp chip in the bottom-right corner. After a push, wait ~60 seconds for Pages to rebuild, then hard-refresh (Cmd/Ctrl+Shift+R) or use an Incognito window. If the chip still doesn't update, verify `.nojekyll` exists on `pps-pricing-config` root — that's the #1 cause of "my push didn't show up."
- **Publish surface:** the `pages-public` branch is what Pages should serve — an orphan branch carrying only the nine calculators, `pps-theme/preview.html` and `.nojekyll`. Pages serves the *entire tree* of whatever branch it publishes from, so publishing `pps-pricing-config` also served every `.php` file as plain text (Pages doesn't execute PHP), plus `docs/MASTER_PRICING_LOGIC.md` and `CLAUDE.md`. Calculator changes get cherry-picked to `pages-public`; nothing else goes on it.
- **Go private (deferred by owner 2026-08-01 until the build is finished).** When ready:
  1. Confirm the GitHub plan allows Pages from a private repo, or the preview URLs go dark.
  2. Flip repo visibility. This is the action that matters — while the repo is public, everything is readable on github.com regardless of what Pages serves, **including full history**, so deleting a file from HEAD does not unpublish it.
  3. Only then is the older dummy-swap dance unnecessary. Legacy restore path, if used: `git checkout pps-real-backup -- <files>`
  - Until then, treat every branch as public: don't commit pricing figures, strategy, or credentials anywhere in the repo.

- Go private protocol: replace files with dummies, flip repo to private. Restore: `git checkout pps-real-backup -- <files>`

## Retired branches

- `gh-pages` (last commit 2026-04-17) — never the live Pages source despite an earlier session's mistaken claim. Archived as `OLD/gh-pages`. Safe to delete locally: `git push origin --delete gh-pages`. Contained an orphan `pb-v2.html` cache-verification duplicate of the perfect-bound calculator with the pre-fix cover-print formula.
