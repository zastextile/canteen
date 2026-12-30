<?php
require_once __DIR__ . '/lib.php';
$me = page_guard('sales');
?><!DOCTYPE html>
<html lang="ur" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>ZAS Canteen — سیلز</title>
<meta name="theme-color" content="#06080F">
<link rel="manifest" href="manifest.json">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;700&family=Noto+Naskh+Arabic:wght@400;600;700&family=Noto+Nastaliq+Urdu:wght@400;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0}
body{background:#06080F;color:#EDF1F8;font-family:'Noto Naskh Arabic',serif;min-height:100vh;padding-bottom:86px;overflow-x:hidden}
.latin{font-family:'Space Grotesk',sans-serif}
header{padding:10px 20px 2px;display:flex;justify-content:space-between;align-items:center}
h1{font-size:22px}
.mute{width:44px;height:44px;border-radius:50%;border:1px solid rgba(255,255,255,.14);background:rgba(255,255,255,.06);color:#EDF1F8;font-size:20px;cursor:pointer}
/* Carousel — each card fixed to one screen height, no vertical scroll */
.rail{display:flex;gap:14px;overflow-x:auto;scroll-snap-type:x mandatory;padding:6px 12px 8px;-webkit-overflow-scrolling:touch}
.rail::-webkit-scrollbar{display:none}
.oc{flex:none;width:min(94vw,420px);height:calc(100vh - 148px);max-height:780px;display:flex;flex-direction:column;scroll-snap-align:center;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);border-radius:28px;overflow:hidden;backdrop-filter:blur(14px);box-shadow:0 8px 32px rgba(0,0,0,.4)}
.oc.preparing{border-color:rgba(79,163,255,.45)}
/* HERO face — big but capped so food + buttons always stay visible */
.hero{position:relative;width:100%;flex:none;height:33%;min-height:150px;background:#1A2338}
.hero img{width:100%;height:100%;object-fit:contain;display:block}
.hero .noface{width:100%;height:100%;display:grid;place-items:center;font-size:90px}
.hero .tok{position:absolute;top:12px;left:12px;background:rgba(255,176,32,.92);color:#1A1205;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:28px;padding:2px 14px;border-radius:14px;z-index:2}
.hero .st{position:absolute;top:12px;right:12px;z-index:2}
/* bottom of hero: scrim + speaker (one side) + amount (other side) */
.hero .scrim{position:absolute;left:0;right:0;bottom:0;height:70px;background:linear-gradient(transparent,rgba(6,8,15,.88));z-index:1;pointer-events:none}
.hero .spk{position:absolute;bottom:10px;inset-inline-end:10px;z-index:2;display:flex;align-items:center;gap:8px;padding:11px 20px;border:none;border-radius:99px;background:linear-gradient(135deg,#FFB020,#F07818);color:#1A1205;font-weight:700;font-size:19px;font-family:inherit;box-shadow:0 6px 20px rgba(240,120,24,.5);cursor:pointer}
.hero .amt{position:absolute;bottom:10px;inset-inline-start:14px;z-index:2;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:32px;color:#FFB020;text-shadow:0 2px 10px rgba(0,0,0,.7);line-height:1.1}
.hero .amt span{font-family:'Noto Naskh Arabic',serif;font-size:16px;color:#EDF1F8;margin-right:6px}
.body{padding:10px 18px 14px;background:#0B0F1A;flex:1;display:flex;flex-direction:column;min-height:0}
.nmrow{display:flex;align-items:center;justify-content:space-between;gap:10px}
.big{font-size:27px;font-weight:700;line-height:1.4}
.timer{font-size:15px;color:#8A93A6}
.timer.late{color:#FF5C5C;font-weight:700}
/* big food tiles */
.foods{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:8px 0;border-top:1px solid rgba(255,255,255,.08);padding-top:10px;flex:1;min-height:96px;align-content:start;overflow-y:auto}
.fd{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.09);border-radius:18px;padding:12px 6px;text-align:center}
.fd .em{font-size:52px;line-height:1.1}
.fd .qn{font-size:20px;font-weight:700;margin-top:4px}
.acts{display:flex;gap:8px;margin-top:8px}
.acts button{flex:1;padding:14px;border-radius:13px;border:1px solid rgba(255,255,255,.15);background:rgba(255,255,255,.07);color:#EDF1F8;font-size:18px;font-family:inherit;cursor:pointer}
.acts .prep{border-color:rgba(79,163,255,.5);color:#4FA3FF}
.acts .done{border-color:rgba(61,214,140,.5);color:#3DD68C}
.pill{display:inline-block;padding:4px 16px;border-radius:99px;font-size:16px;font-weight:700}
.p-pending{background:rgba(255,176,32,.2);color:#FFB020}.p-preparing{background:rgba(79,163,255,.2);color:#4FA3FF}
/* Stock tab — made for a phone in one hand */
.day{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:10px 14px 4px}
.day div{background:linear-gradient(160deg,rgba(255,176,32,.13),rgba(255,255,255,.03));border:1px solid rgba(255,176,32,.22);border-radius:16px;padding:9px 6px;text-align:center;font-size:13px;color:#B9C2D4;line-height:1.5}
.day b{display:block;font-family:'Space Grotesk',sans-serif;font-size:20px;color:#FFB020;line-height:1.3;white-space:nowrap}
.sec{display:flex;align-items:center;gap:9px;margin:18px 18px 8px;font-size:18px;font-weight:700}
.sec i{width:9px;height:9px;border-radius:50%}
.sec span{font-family:'Space Grotesk',sans-serif;font-size:13px;color:#8A93A6;background:rgba(255,255,255,.07);border-radius:99px;padding:1px 10px}
.items{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,310px),1fr));gap:10px;padding:0 14px;align-items:start}
.it{background:rgba(255,255,255,.045);border:1px solid rgba(255,255,255,.08);border-radius:18px;padding:12px}
.it.out{border-color:rgba(255,92,92,.28);background:linear-gradient(170deg,rgba(255,92,92,.07),rgba(255,255,255,.03) 60%)}
.it .top{display:flex;align-items:center;gap:12px}
/* 4:5, the shape dish photos are saved in, so the whole dish shows */
.it .pic{position:relative;width:72px;height:90px;flex:none;border-radius:14px;background:#141A2A;display:grid;place-items:center;font-size:36px;overflow:hidden}
.it .pic img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.it .nm{flex:1;min-width:0;font-family:'Space Grotesk','Noto Naskh Arabic',sans-serif;font-size:18px;font-weight:700;line-height:1.3;overflow-wrap:anywhere}
/* a dish with an Urdu name: that first, the English under it */
.nast{font-family:'Noto Nastaliq Urdu','Jameel Noori Nastaleeq','Urdu Typesetting','Noto Naskh Arabic',serif;line-height:2;font-weight:700}
.en{display:block;font:500 14px/1.3 'Space Grotesk',sans-serif;color:#8A93A6}
.it .left{flex:none;min-width:58px;text-align:center;border-radius:13px;padding:4px 10px 5px;background:rgba(61,214,140,.13);color:#3DD68C;font-size:12px;line-height:1.3}
.it .left b{display:block;font-family:'Space Grotesk',sans-serif;font-size:23px;line-height:1.15}
.it .left.low{background:rgba(255,176,32,.15);color:#FFB020}
.it .left.none{min-width:0;background:rgba(255,92,92,.15);color:#FF8080;font-size:13px;font-weight:700;padding:4px 11px}
.it .nums{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}
.it .nums div{display:flex;justify-content:space-between;align-items:center;gap:6px;background:rgba(255,255,255,.05);border-radius:11px;padding:5px 10px;font-size:14px;color:#8A93A6;line-height:1.35}
.it .nums b{font-family:'Space Grotesk',sans-serif;font-size:17px;color:#EDF1F8}
.it .nums small{font-family:'Space Grotesk',sans-serif;font-size:12px;color:#8A93A6;white-space:nowrap}
.it .nums .t b{color:#FFB020}
.it .mid{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:center;gap:9px;min-height:90px}
.it .hd{display:flex;align-items:center;gap:10px}
.tup{display:flex;align-items:center;gap:8px}
.tup .st{display:flex;align-items:center;height:36px;border-radius:11px;background:rgba(255,255,255,.07);overflow:hidden}
.tup button{border:none;background:none;color:#EDF1F8;font-family:inherit;cursor:pointer;height:36px}
.tup .st button{width:36px;font-size:19px;color:#B9C2D4;line-height:1}
.tup .st button:active{background:rgba(255,255,255,.1)}
.tup .tupn{width:24px;text-align:center;font-size:16px;font-weight:700}
.tup .add{padding:0 16px;border-radius:11px;background:rgba(255,176,32,.16);box-shadow:inset 0 0 0 1px rgba(255,176,32,.5);color:#FFB020;font-size:15px;font-weight:700}
.tup .add:active{background:rgba(255,176,32,.3)}
.tup button[disabled]{opacity:.45;cursor:default}
.it .used{font-size:13px;color:#8A93A6;line-height:1.6}
.it .used b{font-family:'Space Grotesk',sans-serif;color:#B9C2D4}
/* empty-queue pledge */
.pledge{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:34px 20px 20px}
.pl-icon{font-size:62px;line-height:1}
.pl-none{color:#8A93A6;font-size:20px;margin-top:8px}
.pl-card{margin-top:24px;background:linear-gradient(160deg,rgba(255,176,32,.10),rgba(255,255,255,.035));border:1px solid rgba(255,176,32,.28);border-radius:26px;padding:26px 22px;max-width:430px;box-shadow:0 8px 32px rgba(0,0,0,.35)}
.pl-main{font-size:23px;font-weight:700;line-height:2;color:#FFD98A}
.pl-sub{margin-top:18px;padding-top:16px;border-top:1px solid rgba(255,176,32,.2);font-size:18px;line-height:2.1;color:#B9C2D4}
nav{position:fixed;bottom:0;left:0;right:0;display:flex;background:rgba(11,15,26,.92);backdrop-filter:blur(16px);border-top:1px solid rgba(255,255,255,.08);padding:8px 0 max(8px, env(safe-area-inset-bottom));z-index:10}
nav a{flex:1;text-align:center;color:#8A93A6;text-decoration:none;font-size:13px;padding:6px 0;cursor:pointer}
nav a.on{color:#FFB020}
nav a span{display:block;font-size:24px;margin-bottom:2px}
.empty{text-align:center;color:#8A93A6;padding:60px 30px;font-size:22px}
</style>
</head>
<body>
<header>
  <h1 id="ttl">🧾 آرڈر قطار</h1>
  <div style="display:flex;gap:8px">
    <button class="mute" id="mute">🔊</button>
    <button class="mute" onclick="logout()" title="Logout" aria-label="Logout" style="display:grid;place-items:center;color:#FF8080"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 3v9M6.3 6.8a8 8 0 1 0 11.4 0"/></svg></button>
  </div>
</header>
<div id="view"></div>
<nav>
  <a data-t="queue" class="on"><span>🧾</span>آرڈر</a>
  <a data-t="stock"><span>🛒</span>آج کا اسٹاک</a>
</nav>
<script src="<?= asset('app.js') ?>"></script>
<script>
var V=document.getElementById('view'),TAB='queue',TIMER=null,AUDIO={};
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
var muteBtn=document.getElementById('mute');
muteBtn.textContent=sfx.muted?'🔇':'🔊';
muteBtn.onclick=function(){muteBtn.textContent=sfx.toggle()?'🔇':'🔊'};
document.querySelectorAll('nav a').forEach(function(a){a.onclick=function(){sfx.tick();TAB=a.dataset.t;
  document.querySelectorAll('nav a').forEach(function(x){x.classList.toggle('on',x===a)});
  document.getElementById('ttl').textContent=TAB==='queue'?'🧾 آرڈر قطار':'🛒 آج کا اسٹاک';window.scrollTo(0,0);
  IDLE=0;TAB==='queue'?queue():stock();schedule()}});

var urduNum={1:'ایک',2:'دو',3:'تین',4:'چار',5:'پانچ',6:'چھ',7:'سات',8:'آٹھ',9:'نو',10:'دس'};
function ago(ts){
  var s=Math.max(0,(Date.now()-new Date(ts.replace(' ','T')))/1000);
  var m=Math.floor(s/60);
  return {txt:m<1?'ابھی':m+' منٹ',late:m>=10};
}
// clock time the order was placed — e.g. "1:04"
function clock(ts){
  var d=new Date(ts.replace(' ','T')),h=d.getHours(),m=d.getMinutes();
  h=h%12||12;
  return h+':'+(m<10?'0':'')+m;
}

var lastIds='',ROWS=[];
// Worker faces for the card orders in the queue. api.php sends photo_url as
// NULL because it has no picture to give; the faces live on this server, put
// there when the worker tapped at the counter, so the sale screen fetches the
// handful it needs and fills them in itself. Remembered by order id, so the
// same order is never asked about twice however long it sits in the queue.
var FACES={};
async function faces(ids){
  var need=ids.filter(function(i){return !(i in FACES)});
  if(!need.length)return;
  need.forEach(function(i){FACES[i]=null});       // asked: do not ask again
  try{
    var j=await tapi('faces&ids='+need.join(','));
    for(var k in (j.faces||{})) FACES[k]=j.faces[k];
  }catch(e){}
}

async function queue(){
  var j=await api('queue');
  ROWS=j.rows;
  var ids=j.rows.map(function(o){return o.id}).join(',');
  if(ids!==lastIds && lastIds!=='' && TAB==='queue') sfx.whoosh();  // new order arrived
  lastIds=ids;
  if(TAB!=='queue')return;
  paintQueue(ROWS);
  // Second pass: the queue is on screen at once, the faces arrive a moment
  // later and it is repainted. Nothing ever waits for a picture.
  await faces(j.rows.map(function(o){return o.id}));
  if(TAB==='queue') paintQueue(ROWS);
}

// Drawing is split from fetching so the \u23f1 elapsed-time labels can be
// redrawn from rows already in memory, without asking the server again.
function paintQueue(rows){
  var j={rows:rows};
  if(!j.rows.length){
    V.innerHTML='<div class="pledge">'+
      '<div class="pl-icon">🤲</div>'+
      '<div class="pl-none">کوئی آرڈر نہیں</div>'+
      '<div class="pl-card">'+
        '<div class="pl-main">میں اللہ کو حاضر ناظر جان کر عہد کرتا ہوں کہ اپنے ادارے اور اپنے مالک کے ساتھ کبھی خیانت نہیں کروں گا</div>'+
        '<div class="pl-sub">اللہ ہر وقت دیکھ رہا ہے<br>رزقِ حلال میں ہی برکت ہے</div>'+
      '</div></div>';
    return;
  }
  var h='<div class="rail">';
  j.rows.forEach(function(o){
    var t=ago(o.placed_at);
    h+='<div class="oc '+o.status+'">'+
      '<div class="hero">'+
        // A card order shows the worker's own face; anything else falls back
        // to the silhouette exactly as before.
        (function(src){return src?'<img src="'+esc(src)+'" alt="">':'<div class="noface">👤</div>'})(o.photo_url||FACES[o.id])+
        '<div class="tok latin" style="background:none;padding:0">'+ono(o,28)+'</div>'+
        '<div class="st"><span class="pill p-'+o.status+'">'+(o.status==='pending'?'⏳ نیا آرڈر':'تیار ہو رہا ہے')+'</span></div>'+
        '<div class="scrim"></div>'+
        '<div class="amt latin">'+Math.round(o.total)+'<span>روپے</span></div>'+
        '<button class="spk" onclick="speakOrder('+o.id+')">🔊 سنیں</button>'+
      '</div>'+
      '<div class="body">'+
        '<div class="nmrow"><div class="big">'+esc(o.customer_urdu||o.customer)+'</div>'+
        '<div class="timer latin '+(t.late?'late':'')+'">⏱ '+t.txt+' · 🕐 '+clock(o.placed_at)+'</div></div>'+
        '<div class="foods">'+(o.items||[]).map(function(i){
          return '<div class="fd"><div class="em">'+esc(i.emoji||'🍽')+'</div>'+
                 '<div class="qn">'+(urduNum[i.qty]||i.qty)+' '+dn(i.name_urdu,i.name_snapshot)+'</div></div>';
        }).join('')+'</div>'+
        '<div class="acts">'+
          (o.status==='pending'?'<button class="prep" onclick="setStatus('+o.id+',\'preparing\')">تیار کریں</button>':'')+
          '<button class="done" onclick="setStatus('+o.id+',\'delivered\')">حوالے کر دیا ✓</button>'+
        '</div>'+
      '</div></div>';
  });
  V.innerHTML=h+'</div>';
}

window.setStatus=async function(id,st){
  await api('order_status',{id:id,status:st});
  if(st==='delivered'){sfx.chime();celebrate();delete AUDIO[id]}
  else sfx.whoosh();
  queue();
};

window.speakOrder=async function(id){
  sfx.tick();
  if(AUDIO[id]){AUDIO[id].currentTime=0;AUDIO[id].play();return}   // replay cached, no cost
  var j=await api('order_voice',{id:id});
  if(j.url){var a=new Audio(j.url);AUDIO[id]=a;a.play();}
  else if(j.text){speakLocal(j.text)}                              // no API key: device voice
};
function speakLocal(text){
  if(!('speechSynthesis' in window)){toast('اس فون پر آواز دستیاب نہیں',true);return}
  var vs=speechSynthesis.getVoices();
  var v=vs.find(function(x){return /^ur/i.test(x.lang)})||vs.find(function(x){return /^hi/i.test(x.lang)})||vs.find(function(x){return /^ar/i.test(x.lang)})||null;
  var u=new SpeechSynthesisUtterance(text);
  if(v){u.voice=v;u.lang=v.lang}else u.lang='ur-PK';
  u.rate=.85;speechSynthesis.cancel();
  setTimeout(function(){speechSynthesis.speak(u)},60);
  window.__u=u;
}

// Quantities stay Accounts/Admin work, with one exception: a dish that has
// run out can be put back by the counter, up to five, made fresh. Finished
// items used to be hidden here; they are shown now, because a finished item
// is the only one the counter can do anything about.
//
// Its own endpoint, so api.php is untouched.
async function tapi(action,data){
  var init=data
    ? {method:'POST',headers:{'Content-Type':'application/json','X-CSRF':window.CSRF||''},body:JSON.stringify(data)}
    : {method:'GET'};
  var r=await fetch('extras_api.php?a='+action,init);
  if(r.status===401){location.href='index.php';throw new Error('logged out')}
  var j=await r.json();
  if(!j.ok){toast(j.error||'Error',true);throw new Error(j.error||'topup error')}
  return j;
}
// The stock tab asks extras_api.php, not api.php. Two reasons: a dish that has
// never been stocked has no inventory row, so sales_today cannot see it — and
// that is exactly the dish the counter needs to put back on — and api.php, the
// file every screen depends on, is left untouched.
var TMAX=5,PICS=null,STEP={};      // STEP: chosen amounts, kept when the list redraws itself
function dn(ur,en){return ur?'<span class="nast" lang="ur">'+esc(ur)+'</span><bdi class="en" dir="ltr">'+esc(en)+'</bdi>':'<bdi>'+esc(en)+'</bdi>'}
function n0(x){return Math.round(+x||0).toLocaleString('en-US')}
function itemCard(r){
  var id=r.menu_item_id,q=Math.round(+r.qty),pic=PICS&&PICS[String(id)],act='';
  // Finished: the counter may put back up to TMAX, once a day for each dish.
  if(q<=0)act=+r.added>0
    ?'<div class="used">آج <b>'+n0(r.added)+'</b> شامل ہو چکے، مزید مینیجر سے کہیں</div>'
    :'<div class="tup" id="t'+id+'"><div class="st"><button onclick="tstep('+id+',1)" aria-label="plus">+</button>'+
      '<span class="tupn latin" id="tn'+id+'">'+(STEP[id]||1)+'</span>'+
      '<button onclick="tstep('+id+',-1)" aria-label="minus">−</button></div>'+
      '<button class="add" onclick="tadd('+id+')">شامل کریں</button></div>';
  return '<div class="it'+(q>0?'':' out')+'"><div class="top">'+
      '<div class="pic">'+(pic?'<img src="'+esc(pic.url)+'" alt="" loading="lazy">':(r.emoji||'🍽'))+'</div>'+
      '<div class="mid"><div class="hd"><div class="nm">'+dn(r.name_urdu,r.name)+'</div>'+
      (q>0?'<div class="left'+(q<=5?' low':'')+'"><b>'+q+'</b>باقی</div>':'<div class="left none">ختم</div>')+'</div>'+act+'</div>'+
    '</div>'+
    '<div class="nums"><div class="t"><span>آج <b>'+n0(r.today_qty)+'</b></span><small dir="ltr">Rs '+n0(r.today_rs)+'</small></div>'+
      '<div><span>ٹوٹل <b>'+n0(r.total_qty)+'</b></span><small dir="ltr">Rs '+n0(r.total_rs)+'</small></div></div></div>';
}
async function stock(){
  if(!PICS){PICS={};api('dish_photo_list').then(function(p){PICS=p.photos||{};if(TAB==='stock')stock()}).catch(function(){})}
  var j=await tapi('stock');
  if(TAB!=='stock')return;
  var rows=j.rows||[],d=j.today||{}; TMAX=j.max||5;
  if(!rows.length){V.innerHTML='<div class="empty">🛒<br>آج کوئی اسٹاک نہیں</div>';return}
  function group(title,color,list){return list.length?'<div class="sec"><i style="background:'+color+'"></i>'+title+' <span>'+list.length+'</span></div><div class="items">'+list.map(itemCard).join('')+'</div>':''}
  V.innerHTML='<div class="day"><div>آج کی فروخت<b dir="ltr">Rs '+n0(d.rs)+'</b></div><div>آج کے آرڈر<b>'+n0(d.orders)+'</b></div><div>آج کے آئٹم<b>'+n0(d.qty)+'</b></div></div>'+
    group('ختم ہو گیا','#FF5C5C',rows.filter(function(r){return Math.round(+r.qty)<=0}))+
    group('موجود ہے','#3DD68C',rows.filter(function(r){return Math.round(+r.qty)>0}));
}

// How many to put back, 1..TMAX. Kept on the screen only; the server checks it
// again, and checks the dish really is at zero, before anything is written.
function tstep(id,by){
  var n=document.getElementById('tn'+id); if(!n)return;
  STEP[id]=Math.min(TMAX,Math.max(1,(+n.textContent||1)+by));
  n.textContent=STEP[id];
}
async function tadd(id){
  var n=document.getElementById('tn'+id), box=document.getElementById('t'+id);
  if(!n||!box)return;
  var v=+n.textContent||1;
  box.querySelectorAll('button').forEach(function(b){b.disabled=true});
  try{
    var j=await tapi('topup',{menu_item_id:id,qty:v});
    delete STEP[id];
    toast(j.name+' +'+j.qty);
    LASTSV='';            // force the next poll to redraw
    await stock();
  }catch(e){
    box.querySelectorAll('button').forEach(function(b){b.disabled=false});
  }
}

// ---- live refresh ----
// Polls a ~40-byte fingerprint and only re-fetches the screen when it changes.
// Stops completely while the phone is asleep or the tab is in the background,
// and backs off to 15s then 30s when nothing has happened — snapping straight
// back to 8s the moment an order arrives or the counter touches the screen.
var LASTV='',LASTSV='',IDLE=0,POLLT=null;
function delay(){return IDLE>=8?30000:IDLE>=4?15000:8000}
function schedule(){clearTimeout(POLLT);POLLT=setTimeout(poll,delay())}
async function poll(){
  if(document.hidden){schedule();return}            // asleep: ask for nothing at all
  try{
    var j=await api('queue_ver'),changed=false;
    if(j.v!==LASTV){LASTV=j.v;changed=true;if(TAB==='queue')await queue()}
    if(j.sv!==LASTSV){LASTSV=j.sv;changed=true;if(TAB==='stock')await stock()}
    IDLE=changed?0:IDLE+1;
  }catch(e){IDLE++}
  schedule();
}
document.addEventListener('visibilitychange',function(){
  if(!document.hidden){IDLE=0;clearTimeout(POLLT);poll()}   // wake: check at once
});
['pointerdown','keydown'].forEach(function(ev){
  addEventListener(ev,function(){if(IDLE>3){IDLE=0;schedule()}},{passive:true});
});
// Elapsed-time labels tick locally from the rows already held — no server call.
setInterval(function(){if(TAB==='queue'&&ROWS.length&&!document.hidden)paintQueue(ROWS)},20000);

boot().then(function(){
  poll();   // the first poll both draws the queue and records its fingerprint
});
</script>
</body>
</html>
