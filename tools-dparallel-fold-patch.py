#!/usr/bin/env python3
"""Brochure double-parallel 3D fold + downloadable preview (2026-12-10, owner:
"Double parallel 3d fold render on the site has panels clipping through"; "I can't download
a copy as I can with the booklet 3D preview").

The old fold kept panel 1 fixed and folded the right half over the FRONT, then the
pair (2,3) over the front again around an axis on the bottom layer: panel 3 swung through
panels 1 and 4 (impossible on paper), and the folded piece showed an INSIDE panel as its
cover. The template says the covers are the two middle panels of the outside (2 "Back",
3 "Front") and the shorter end panels tuck in. A sheet folded "in half, then in half
again" always leaves one END panel outside, so that template can only be reached by folding
both ends in first and then folding at the centre. That is what is drawn now (panel 3 stays
put): front to back = panel 3 (front cover), 4, 1, 2 (back cover). No panel crosses another. Same fix in the downloadable preview.

Also: the brochure's 3D modal gets "Share / Download HTML" like the booklet's, built from
the same buildPreviewHtml() the approval package uses (needs artwork).
Usage: tools-dparallel-fold-patch.py IN.html OUT.html"""
import sys
s = open(sys.argv[1], encoding='utf-8').read()
assert 'ppsFoldPreviewHtml' not in s, 'already patched'
E = []
def rep(old, new, count=1):
    assert s.count(old) == count, (count, s.count(old), old[:90])
    E.append((old, new))

OLDV = '{label:"Front (Open)",sc:[8,-4,0,0],f:[0,0],tzf:[0,0]},{label:"First Bifold",sc:[20,-30,60,0],f:[-175,0],tzf:[0.04,0]},{label:"Folded (Front)",sc:[20,-30,80,0],f:[-175,-175],tzf:[0.04,0.08]},{label:"Folded (Back)",sc:[20,150,80,0],f:[-175,-175],tzf:[0.04,0.08]},{label:"Back (Open)",sc:[8,174,0,0],f:[0,0],tzf:[0,0]}'
NEWV = '{label:"Front (Open)",sc:[8,-4,0,0],f:[0,0],tzf:[0,0,0]},{label:"Ends Folded In",sc:[20,-30,0,0],f:[178,0],tzf:[0,-0.03,-0.03]},{label:"Folded (Front)",sc:[20,-30,-50,0],f:[179,179],tzf:[-0.09,-0.03,-0.03]},{label:"Folded (Back)",sc:[20,150,-50,0],f:[179,179],tzf:[-0.09,-0.03,-0.03]},{label:"Back (Open)",sc:[8,174,0,0],f:[0,0],tzf:[0,0,0]}'
rep(OLDV, NEWV, 2)

# ---- in-page renderer -------------------------------------------------------------
i = s.index('function foldBuildDParallel('); j = s.index('function foldBuildTri(', i)
rep(s[i:j], 'function foldBuildDParallel(pw,ph,iW,iH,isP,fSrc,bSrc,fRW,fRH,bRW,bRH,swap){'
  'const F=idx=>foldMkF(idx,4,pw,ph,iW,iH,isP,fSrc,bSrc,!!swap,fRW,fRH,bRW,bRH);'
  'const W=(l,idx)=>\'<div class="fold-panel-wrap" style="left:\'+l+\'px;top:0;width:\'+pw+\'px;height:\'+ph+\'px">\'+F(idx)+\'</div>\';'
  'const H=(id,l,o)=>\'<div class="fold-hinge" id="\'+id+\'" style="left:\'+l+\'px;top:0;width:\'+pw+\'px;height:\'+ph+\'px;transform-origin:\'+o+\' center">\';'
  'return W(2*pw,2)+H("fh2",3*pw,"left")+W(0,3)+"</div>"+H("fh1a",pw,"right")+W(0,1)+H("fh1b",-pw,"right")+W(0,0)+"</div></div>";}')
OLDA = 'else if(fold.mode==="dparallel"){const[a1,a2]=view.f;const tzf=view.tzf||[0,0];const fh1a=$("fh1a"),fh1b=$("fh1b"),fh2=$("fh2");const pw=fh2?parseInt(fh2.style.width)||0:0;const tz1=tzf[0]?`translateZ(${(tzf[0]*pw).toFixed(1)}px) `:"";const tz2=tzf[1]?`translateZ(${(tzf[1]*pw).toFixed(1)}px) `:"";if(fh1a)fh1a.style.transform=`${tz1}rotateY(${a1*s}deg)`;if(fh1b)fh1b.style.transform=`${tz1}rotateY(${a1*s}deg)`;if(fh2)fh2.style.transform=`${tz2}rotateY(${a2*s}deg)`;}'
NEWA = ('else if(fold.mode==="dparallel"){const[a1,a2]=view.f;const tzf=view.tzf||[0,0,0];const fB=$("fh1a"),fC=$("fh1b"),fA=$("fh2");'
  'const pw=fA?parseInt(fA.style.width)||0:0;const tz=k=>tzf[k]?"translateZ("+(tzf[k]*pw).toFixed(1)+"px) ":"";'
  'if(fB)fB.style.transform=tz(0)+"rotateY("+(-a2*s)+"deg)";if(fA)fA.style.transform=tz(1)+"rotateY("+(a1*s)+"deg)";if(fC)fC.style.transform=tz(2)+"rotateY("+(-a1*s)+"deg)";}')
rep(OLDA, NEWA)

# ---- downloadable preview (inside an escaped template literal: no backticks or ${ here) ----
i = s.index('function buildDParallel(scene,'); j = s.index('function buildTriFold(', i)
rep(s[i:j], """function buildDParallel(scene,pw,ph,iW,iH,isP,swap){
  // Panel 3 ("Front") stays put. The end panels 1 and 4 fold in first, then the left half
  // folds behind at the centre crease. Front to back: 3 (front cover), 4, 1, 2 (back cover). No panel crosses another.
  const pos=function(o){return isP?('left:0;top:'+o+'px;'):('left:'+o+'px;top:0;');};
  const W=function(o,idx){return '<div class="panel-wrap" style="'+pos(o)+'width:'+pw+'px;height:'+ph+'px;">'+mkF(idx,4,pw,ph,iW,iH,isP,!!swap)+'</div>';};
  const step=isP?ph:pw;
  const H=function(id,o,end){return '<div class="hinge" id="'+id+'" style="'+pos(o)+'width:'+pw+'px;height:'+ph+'px;transform-origin:'+(isP?('center '+(end?'bottom':'top')):((end?'right':'left')+' center'))+';">';};
  scene.innerHTML=W(2*step,2)+H('dpHinge2',3*step,false)+W(0,3)+'</div>'+H('dpHinge1a',step,true)+W(0,1)+H('dpHinge1b',-step,true)+W(0,0)+'</div></div>';
}

""")
i = s.index("} else if(fold.mode==='dparallel'){\n    // view.f"); j = s.index("  } else {\n    const tzf=view.tzf;", i)
rep(s[i:j], """} else if(fold.mode==='dparallel'){
    // view.f = [ends in, centre fold]; tzf = [panels 1+2, panel 4, panel 1] depth, as a share of the panel width.
    const a1=view.f[0],a2=view.f[1];const tzf=view.tzf||[0,0,0];
    const fB=$('dpHinge1a'),fC=$('dpHinge1b'),fA=$('dpHinge2');
    const pw=fA?parseInt(isP?fA.style.height:fA.style.width)||0:0;
    const tz=function(k){return tzf[k]?'translateZ('+(tzf[k]*pw).toFixed(1)+'px) ':'';};
    const r=isP?'rotateX(':'rotateY(',g=isP?-1:1;
    if(fB)fB.style.transform=tz(0)+r+(-g*a2*s)+'deg)';
    if(fA)fA.style.transform=tz(1)+r+(g*a1*s)+'deg)';
    if(fC)fC.style.transform=tz(2)+r+(-g*a1*s)+'deg)';
""")

# ---- download button on the 3D modal ------------------------------------------------
rep('function buildPreviewHtml(){', 'if(typeof window!=="undefined")window.__ppsFoldPreviewHtml=()=>buildPreviewHtml();function buildPreviewHtml(){')
OLDB = 'v.label))),React.createElement("div",{style:{flex:1,display:"flex",alignItems:"center",justifyContent:"center",padding:"0 10px",overflow:"hidden"}},React.createElement("div",{style:{width:"100%",maxWidth:700,margin:"0 auto"}},React.createElement(FoldRenderer'
NEWB = ('v.label)),React.createElement("button",{type:"button",title:"Download a self-contained HTML file of this 3D preview \\u2014 save it or email it to share",'
  'onClick:()=>{let b=null;try{b=window.__ppsFoldPreviewHtml&&window.__ppsFoldPreviewHtml();}catch(e){b=null;}'
  'if(!b){alert("Upload your artwork first \\u2014 the downloadable preview shows your own design.");return;}'
  'const u=URL.createObjectURL(b);const a=document.createElement("a");a.href=u;a.download="brochure_3d_preview.html";document.body.appendChild(a);a.click();document.body.removeChild(a);setTimeout(()=>URL.revokeObjectURL(u),5000);},'
  'style:{padding:"7px 13px",borderRadius:6,cursor:"pointer",fontFamily:"inherit",fontSize:11,fontWeight:600,background:"rgba(0,126,255,.12)",border:`1px solid ${CK.cyan}`,color:CK.cyan}},"\\u2B07 Share / Download HTML")),'
  'React.createElement("div",{style:{flex:1,display:"flex",alignItems:"center",justifyContent:"center",padding:"0 10px",overflow:"hidden"}},React.createElement("div",{style:{width:"100%",maxWidth:700,margin:"0 auto"}},React.createElement(FoldRenderer')
rep(OLDB, NEWB)

for o, n in E: s = s.replace(o, n)
assert '</script' not in ''.join(n for _, n in E)
open(sys.argv[2], 'w', encoding='utf-8').write(s)
print('patched', sys.argv[2], len(E), 'edits')
