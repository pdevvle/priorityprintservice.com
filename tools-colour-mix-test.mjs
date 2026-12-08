// Loads each patched calculator in Chromium and runs its shipped ppsAnalyzePdfRisks on
// order 88090's shape (covers RGB-blended, inside CMYK) and on clean controls.
// Usage: node tools-colour-mix-test.mjs DIR mixed.pdf clean1.pdf [clean2.pdf...]
import { createRequire } from 'module'; const { chromium } = createRequire(import.meta.url)('playwright'); import fs from 'fs'; import path from 'path';
const [dir, mixed, ...clean] = process.argv.slice(2);
const b = await chromium.launch(); let fail = 0;
for (const f of fs.readdirSync(dir).filter(f => /^calc-.*\.html$/.test(f) && fs.readFileSync(path.join(dir, f), 'utf8').includes('ppsPdfColourMix'))) {
  const s = fs.readFileSync(path.join(dir, f), 'utf8');
  const i = s.indexOf('window.ppsPdfColourMix'), j = s.indexOf('window.ppsAnalyzePdfRisks = async');
  const k = s.indexOf('\n};', s.indexOf('return risks;', j)) + 3;
  const p = await b.newPage(); await p.setContent('<html></html>');
  await p.addScriptTag({ content: s.slice(i, k) });
  for (const [file, want] of [[mixed, true], ...clean.map(c => [c, false])]) {
    const got = await p.evaluate(async (b64) => {
      const u8 = Uint8Array.from(atob(b64), c => c.charCodeAt(0));
      window.pdfjsLib = { OPS: {} };
      const doc = { numPages: 0, getData: async () => u8, getOptionalContentConfig: async () => null };
      return (await window.ppsAnalyzePdfRisks(doc)).some(r => /colour settings/.test(r));
    }, fs.readFileSync(file).toString('base64'));
    const ok = got === want; if (!ok) fail++;
    console.log(ok ? 'ok  ' : 'FAIL', f, path.basename(file), got);
  }
  await p.close();
}
await b.close(); process.exit(fail ? 1 : 0);
