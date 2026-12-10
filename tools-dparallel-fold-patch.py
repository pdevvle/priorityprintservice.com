#!/usr/bin/env python3
"""Brochure double-parallel fold: 3D preview, template and downloadable preview
(2026-12-10, owner: "Double parallel 3d fold render on the site has panels clipping through";
"I can't download a copy as I can with the booklet 3D preview"; and, on the first fix that
tucked the ends in: "a dbl gate fold is ends in then center. A double parallel is half and half
again").

Before: the fold folded the right half over the FRONT, then the pair over again around an axis
on the bottom layer, so panel 3 swung through panels 1 and 4, and the folded piece showed an
inside panel as its cover. The template (`dparallel4`) named the two MIDDLE panels Back/Front
with both ends shorter - a double gate's layout.

Now (outside face, panels 1-4 left to right): fold 1 at the centre swings 1+2 behind 3+4;
fold 2 swings 3 (with 2) behind 4. Front to back: 4 (Front cover), 1, 2, 3 (Back cover).
Panel 1's crease with 2 lands on top of 3|4's, so 1 rides along by counter-rotating (same axis).
Template labels follow ("Inner Left, Inner Right, Back, Front"), and the panels wrapped inside
the outer crease (1, 2) are the shorter ones: OFFSETS [-1,-1,1,1] x 1/32".
Same fold in the downloadable preview; the 3D modal gets "Share / Download HTML" like the
booklet's, from the same buildPreviewHtml() the approval package uses (needs artwork).
Usage: tools-dparallel-fold-patch.py IN.html OUT.html"""
import sys
s = open(sys.argv[1], encoding='utf-8').read()
assert 'ppsFoldPreviewHtml' not in s, 'already patched'
E = []
def rep(old, new, count=1):
    assert s.count(old) == count, (count, s.count(old), old[:90])
    E.append((old, new))

# ---- template: labels and panel widths ------------------------------------------------
rep('dparallel4:{front:["Inside Left","Back","Front","Inside Right"],back:["Inside 1","Inside 2","Inside 3","Inside 4"]}',
    'dparallel4:{front:["Inner Left","Inner Right","Back","Front"],back:["Inside 1","Inside 2","Inside 3","Inside 4"]}')
rep('dgate4:[-1,1,1,-1],dparallel4:[-1,1,1,-1]', 'dgate4:[-1,1,1,-1],dparallel4:[-1,-1,1,1]')

# ---- views (two copies: modal + downloadable) -----------------------------------------
OLDV = '{label:"Front (Open)",sc:[8,-4,0,0],f:[0,0],tzf:[0,0]},{label:"First Bifold",sc:[20,-30,60,0],f:[-175,0],tzf:[0.04,0]},{label:"Folded (Front)",sc:[20,-30,80,0],f:[-175,-175],tzf:[0.04,0.08]},{label:"Folded (Back)",sc:[20,150,80,0],f:[-175,-175],tzf:[0.04,0.08]},{label:"Back (Open)",sc:[8,174,0,0],f:[0,0],tzf:[0,0]}'
NEWV = ('{label:"Front (Open)",sc:[8,-4,0,0],f:[0,0],tzf:[0,0,0],shift:0},'
        '{label:"First Fold (Half)",sc:[20,-30,0,0],f:[178,0],tzf:[-0.03,0,0],shift:-1},'
        '{label:"Folded (Front)",sc:[20,-30,0,0],f:[179,179],tzf:[-0.03,-0.09,0.03],shift:-1.5},'
        '{label:"Folded (Back)",sc:[20,150,0,0],f:[179,179],tzf:[-0.03,-0.09,0.03],shift:-1.5},'
        '{label:"Back (Open)",sc:[8,174,0,0],f:[0,0],tzf:[0,0,0],shift:0}')
rep(OLDV, NEWV, 2)

# ---- in-page renderer -----------------------------------------------------------------
# ids: fhS shift wrapper, fh2 = X (panel 3, fold 2), fh1a = Y (panel 2, fold 1), fh1b = Z (panel 1)
i = s.index('function foldBuildDParallel('); j = s.index('function foldBuildTri(', i)
rep(s[i:j], 'function foldBuildDParallel(pw,ph,iW,iH,isP,fSrc,bSrc,fRW,fRH,bRW,bRH,swap){'
  'const F=idx=>foldMkF(idx,4,pw,ph,iW,iH,isP,fSrc,bSrc,!!swap,fRW,fRH,bRW,bRH);'
  'const W=(l,idx)=>\'<div class="fold-panel-wrap" style="left:\'+l+\'px;top:0;width:\'+pw+\'px;height:\'+ph+\'px">\'+F(idx)+\'</div>\';'
  'const H=id=>\'<div class="fold-hinge" id="\'+id+\'" style="left:\'+(id==="fh2"?2*pw:-pw)+\'px;top:0;width:\'+pw+\'px;height:\'+ph+\'px;transform-origin:right center">\';'
  'return \'<div class="fold-hinge" id="fhS" style="left:0;top:0;width:\'+iW+\'px;height:\'+ph+\'px">\'+W(3*pw,3)+H("fh2")+W(0,2)+H("fh1a")+W(0,1)+H("fh1b")+W(0,0)+"</div></div></div></div>";}')
OLDA = 'else if(fold.mode==="dparallel"){const[a1,a2]=view.f;const tzf=view.tzf||[0,0];const fh1a=$("fh1a"),fh1b=$("fh1b"),fh2=$("fh2");const pw=fh2?parseInt(fh2.style.width)||0:0;const tz1=tzf[0]?`translateZ(${(tzf[0]*pw).toFixed(1)}px) `:"";const tz2=tzf[1]?`translateZ(${(tzf[1]*pw).toFixed(1)}px) `:"";if(fh1a)fh1a.style.transform=`${tz1}rotateY(${a1*s}deg)`;if(fh1b)fh1b.style.transform=`${tz1}rotateY(${a1*s}deg)`;if(fh2)fh2.style.transform=`${tz2}rotateY(${a2*s}deg)`;}'
NEWA = ('else if(fold.mode==="dparallel"){const[a1,a2]=view.f;const tzf=view.tzf||[0,0,0];const fY=$("fh1a"),fZ=$("fh1b"),fX=$("fh2"),fS=$("fhS");'
  'const pw=fX?parseInt(fX.style.width)||0:0;const tz=k=>tzf[k]?"translateZ("+(tzf[k]*pw).toFixed(1)+"px) ":"";'
  'if(fS)fS.style.transform="translateX("+((view.shift||0)*pw).toFixed(1)+"px)";'
  'if(fY)fY.style.transform=tz(0)+"rotateY("+(-a1*s)+"deg)";if(fX)fX.style.transform=tz(1)+"rotateY("+(-a2*s)+"deg)";if(fZ)fZ.style.transform=tz(2)+"rotateY("+(a2*s)+"deg)";}')
rep(OLDA, NEWA)

# ---- downloadable preview (inside an escaped template literal: no backticks or ${ here) ----
i = s.index('function buildDParallel(scene,'); j = s.index('function buildTriFold(', i)
rep(s[i:j], """function buildDParallel(scene,pw,ph,iW,iH,isP,swap){
  // Half, then half again. Fold 1 (centre) swings panels 1+2 behind 3+4; fold 2 swings 3 (with 2)
  // behind 4, while 1 counter-rotates on the same crease and stays put.
  // Front to back: 4 (Front cover), 1, 2, 3 (Back cover). No panel crosses another.
  const step=isP?ph:pw;
  const pos=function(o){return isP?('left:0;top:'+o+'px;'):('left:'+o+'px;top:0;');};
  const W=function(o,idx){return '<div class="panel-wrap" style="'+pos(o)+'width:'+pw+'px;height:'+ph+'px;">'+mkF(idx,4,pw,ph,iW,iH,isP,!!swap)+'</div>';};
  const H=function(id,o){return '<div class="hinge" id="'+id+'" style="'+pos(o)+'width:'+pw+'px;height:'+ph+'px;transform-origin:'+(isP?'center bottom':'right center')+';">';};
  scene.innerHTML='<div class="hinge" id="dpShift" style="left:0;top:0;width:'+(isP?pw:iW)+'px;height:'+(isP?iH:ph)+'px;">'
    +W(3*step,3)+H('dpHinge2',2*step)+W(0,2)+H('dpHinge1a',-step)+W(0,1)+H('dpHinge1b',-step)+W(0,0)+'</div></div></div></div>';
}

""")
i = s.index("} else if(fold.mode==='dparallel'){\n    // view.f"); j = s.index("  } else {\n    const tzf=view.tzf;", i)
rep(s[i:j], """} else if(fold.mode==='dparallel'){
    // view.f = [fold 1 (centre), fold 2]; tzf = [panel 2's hinge, panel 3's, panel 1's] depth as a
    // share of the panel; view.shift keeps the folded piece centred, in panel widths.
    const a1=view.f[0],a2=view.f[1];const tzf=view.tzf||[0,0,0];
    const fY=$('dpHinge1a'),fZ=$('dpHinge1b'),fX=$('dpHinge2'),fS=$('dpShift');
    const pw=fX?parseInt(isP?fX.style.height:fX.style.width)||0:0;
    const tz=function(k){return tzf[k]?'translateZ('+(tzf[k]*pw).toFixed(1)+'px) ':'';};
    const r=isP?'rotateX(':'rotateY(',g=isP?-1:1;
    if(fS)fS.style.transform=(isP?'translateY(':'translateX(')+((view.shift||0)*pw).toFixed(1)+'px)';
    if(fY)fY.style.transform=tz(0)+r+(-g*a1*s)+'deg)';
    if(fX)fX.style.transform=tz(1)+r+(-g*a2*s)+'deg)';
    if(fZ)fZ.style.transform=tz(2)+r+(g*a2*s)+'deg)';
""")

# ---- download button on the 3D modal ------------------------------------------------------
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
