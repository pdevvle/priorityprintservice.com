window.ppsPdfColourMix = async function (bytes) {
  // Pages that blend in different colour spaces (or none) print as different shades
  // (order 88090: covers blended in sRGB, inside in SWOP CMYK, front cover in neither).
  try {
    var u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    if (u8.length > 150e6) return null;
    var lat = function (a) { var s = "", n = a.length, i = 0; for (; i < n; i += 32768) s += String.fromCharCode.apply(null, a.subarray(i, Math.min(n, i + 32768))); return s; };
    var src = lat(u8), texts = [src], re = /\/Type\s*\/ObjStm/g, m, inflated = 0;
    while ((m = re.exec(src)) && inflated < 400) {
      var st = src.indexOf("stream", m.index); if (st < 0) break;
      var dictStart = src.lastIndexOf("obj", m.index);
      if (!/FlateDecode/.test(src.slice(dictStart, st))) continue;
      var b = st + 6; if (src[b] === "\r") b++; if (src[b] === "\n") b++;
      var e = src.indexOf("endstream", b); if (e < 0) break; while (e > b && (src[e - 1] === "\n" || src[e - 1] === "\r")) e--;
      try {
        var ds = new DecompressionStream("deflate");
        var out = new Uint8Array(await new Response(new Blob([u8.subarray(b, e)]).stream().pipeThrough(ds)).arrayBuffer());
        var fm = src.slice(dictStart, st).match(/\/First\s+(\d+)/); texts.push({ tx: lat(out), first: fm ? +fm[1] : 0 }); inflated++;
      } catch (e1) {}
    }
        // object number -> body, for direct objects and object-stream members
    var objs = {}, om, ore = /(\d+)\s+0\s+obj\b([\s\S]*?)endobj/g;
    while ((om = ore.exec(src))) objs[om[1]] = om[2];
    for (var t = 1; t < texts.length; t++) {
      var tx = texts[t].tx, first = texts[t].first;
      var nums = tx.slice(0, first).trim().split(/\s+/).map(Number);
      for (var k = 0; k + 1 < nums.length; k += 2) {
        var a = nums[k + 1], bnd = k + 3 < nums.length ? nums[k + 3] : tx.length - first;
        objs[nums[k]] = { rel: [a, bnd], tx: tx, base: first };
      }
    }
    var body = function (n) {
      var o = objs[n]; if (o == null) return "";
      if (typeof o === "string") return o;
      return o.tx.slice(o.base + o.rel[0], o.base + o.rel[1]);
    };
    var fam = function (cs) {
      if (!cs) return "none";
      var r = cs.match(/^(\d+)\s+0\s+R$/); if (r) cs = body(r[1]).trim();
      if (/RGB/.test(cs)) return "RGB"; if (/CMYK/.test(cs)) return "CMYK"; if (/Gray/.test(cs)) return "Gray";
      var icc = cs.match(/ICCBased\s*(\d+)\s+0\s+R/); if (icc) { var n = (body(icc[1]).match(/\/N\s+(\d)/) || [])[1]; return n === "4" ? "CMYK" : n === "3" ? "RGB" : n === "1" ? "Gray" : "other"; }
      return "other";
    };
    var keys = [], pre = /\/Type\s*\/Page(?![a-zA-Z])/;
    Object.keys(objs).forEach(function (n) {
      var bd = body(n); if (!pre.test(bd)) return;
      var g = bd.match(/\/Group\s*(\d+)\s+0\s+R/), gb = g ? body(g[1]) : (bd.match(/\/Group\s*(<<[\s\S]*?>>)/) || [])[1] || "";
      var cs = (gb.match(/\/CS\s*(\/\w+|\d+\s+0\s+R|\[[^\]]*\])/) || [])[1];
      keys.push(fam(cs));
    });
    var has = function (k) { return keys.indexOf(k) >= 0; };
    // RGB-blended pages beside CMYK-blended or unblended ones: the 88090 shape.
    return has("RGB") && (has("CMYK") || has("none")) ? keys : null;
  } catch (e) { return null; }
};
