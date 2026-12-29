// Impose changes a page's drawing text (hairlines, masks to clips, merged jobs) without touching a
// letter. argv[2]: a JSON list of [how, base64 PDF]. For each, the page's drawing text (and its forms')
// after the engine's own step, as base64. Run by test_text_kept.py.
const fs = require("fs");
const path = require("path");
const { chromium } = require("playwright");
const root = path.resolve(__dirname, "../..");
const tool = process.env.PPS_IMPOSE_TOOL || path.join(root, "imposition-tool.html");

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  // the real page, with its libraries served from imposition-vendor/ instead of the internet
  await page.route("**/*", r => {
    const u = r.request().url(), f = path.join(root, "imposition-vendor", path.basename(new URL(u).pathname));
    if (u === "http://tool.test/") return r.fulfill({ contentType: "text/html; charset=utf-8", body: fs.readFileSync(tool) });
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ contentType: "text/javascript", headers: { "access-control-allow-origin": "*" }, body: fs.readFileSync(f) }) : r.abort();
  });
  await page.goto("http://tool.test/");
  await page.waitForFunction(() => window.__ppsImpose && window.PDFLib, null, { timeout: 60000 });
  const out = await page.evaluate(async cases => {
    const PL = window.PDFLib, E = window.__ppsImpose, N = PL.PDFName.of, res = [];
    const b64 = b => { let t = ""; for (const c of b) t += String.fromCharCode(c); return btoa(t); };
    for (const [how, data] of cases) {
      const u = Uint8Array.from(atob(data), c => c.charCodeAt(0));
      const doc = how === "load" ? await E.loadPdf(u, "artwork") : await PL.PDFDocument.load(u);
      if (how === "merge") E.stripWhiteFills(doc, [1], { white: true, kNeutral: true });
      if (how === "gray") await E.grayImagesOnPages(doc, [1], []);
      const d2 = await PL.PDFDocument.load(await doc.save({ useObjectStreams: false })), ctx = d2.context, pg = d2.getPage(0).node;
      const c = pg.Contents(), parts = c instanceof PL.PDFArray ? c.asArray().map(r => ctx.lookup(r)) : [c];
      const read = st => b64(PL.decodePDFRawStream(st).decode());
      const xo = pg.Resources().lookup(N("XObject")), forms = {};
      if (xo) for (const [k, r] of xo.entries()) { const st = ctx.lookup(r); if (String(st.dict.get(N("Subtype"))) === "/Form") forms[String(k)] = read(st); else forms[String(k)] = String(st.dict.lookup(N("ColorSpace"))); }
      res.push({ page: parts.map(read), forms });
    }
    return res;
  }, JSON.parse(fs.readFileSync(process.argv[2], "utf8")));
  console.log(JSON.stringify(out)); await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
