(function(){
'use strict';
function init(root){
 if(!window.UARtReader||root.dataset.readerReady==='1')return;
 root.dataset.readerReady='1';
 const d=window.UARtReader,list=root.querySelector('.uart-story-list'),reader=root.querySelector('.uart-reader');
 const scene=reader.querySelector('.uart-scene'),title=root.querySelector('.uart-reader-title'),description=root.querySelector('.uart-scene-description');
 const textBox=root.querySelector('.uart-mixed-text'),back=root.querySelector('.uart-reader-back');
 const listen=root.querySelector('.uart-listen'),stop=root.querySelector('.uart-stop');
 let current=null,queue=[],queueIndex=0,paused=false;
 function clearActive(){textBox.querySelectorAll('.uart-speaking').forEach(x=>x.classList.remove('uart-speaking'));}
 function halt(){if(window.speechSynthesis)window.speechSynthesis.cancel();queue=[];queueIndex=0;paused=false;clearActive();listen.textContent='▶ '+d.labels.play;}
 function splitRuns(text){
  const re=/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[А-Яа-яЁёІіЇїЄєҐґ0-9]+|[^A-Za-zА-Яа-яЁёІіЇїЄєҐґ0-9]+/g;
  const runs=[];let m;
  while((m=re.exec(text))!==null){
   const part=m[0],letters=/[A-Za-zА-Яа-яЁёІіЇїЄєҐґ]/.test(part);
   const lang=/[A-Za-z]/.test(part)?'en-US':'uk-UA',last=runs[runs.length-1];
   if(!letters&&last){last.text+=part;last.end=re.lastIndex;continue;}
   if(last&&last.lang===lang){last.text+=part;last.end=re.lastIndex;}
   else runs.push({lang,text:part,start:m.index,end:re.lastIndex});
  }
  return runs;
 }
 function selectVoice(lang){
  const voices=window.speechSynthesis.getVoices()||[];
  return voices.find(v=>v.lang.toLowerCase()===lang.toLowerCase())||
   voices.find(v=>v.lang.toLowerCase().startsWith(lang.slice(0,2).toLowerCase()))||null;
 }
 function speakNext(){
  if(queueIndex>=queue.length){clearActive();listen.textContent='▶ '+d.labels.play;return;}
  const item=queue[queueIndex++],u=new SpeechSynthesisUtterance(item.text);
  u.lang=item.lang;u.rate=.92;u.pitch=1;
  const voice=selectVoice(item.lang);if(voice)u.voice=voice;
  u.onboundary=e=>{
   if(e.name!=='word')return;
   const pos=item.start+e.charIndex;
   clearActive();
   const active=Array.from(textBox.querySelectorAll('[data-start]')).find(el=>pos>=Number(el.dataset.start)&&pos<Number(el.dataset.end));
   if(active)active.classList.add('uart-speaking');
  };
  u.onend=()=>{clearActive();speakNext();};
  u.onerror=()=>{clearActive();speakNext();};
  window.speechSynthesis.speak(u);
 }
 function play(){
  halt();if(!('speechSynthesis'in window)){alert('Ваш браузер не підтримує озвучення.');return;}
  queue=splitRuns(current.text);queueIndex=0;listen.textContent='Ⅱ '+d.labels.pause;speakNext();
 }
 list.addEventListener('click',e=>{
  const card=e.target.closest('[data-scene]');if(!card)return;
  current=d.scenes[card.dataset.scene];if(!current)return;
  title.textContent=current.title;description.textContent=current.description;
  textBox.textContent='';
  const re=/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[А-Яа-яЁёІіЇїЄєҐґ0-9]+|[^A-Za-zА-Яа-яЁёІіЇїЄєҐґ0-9]+/g;
  let m;while((m=re.exec(current.text))!==null){
   const span=document.createElement('span');span.textContent=m[0];span.dataset.start=m.index;span.dataset.end=re.lastIndex;
   if(/[A-Za-z]/.test(m[0]))span.className='uart-english-word';
   textBox.appendChild(span);
  }
  scene.className='uart-scene uart-theme-'+current.theme;
  list.hidden=true;reader.hidden=false;halt();
 });
 listen.addEventListener('click',()=>{if(speechSynthesis.speaking&&!speechSynthesis.paused){speechSynthesis.pause();paused=true;listen.textContent='▶ Продовжити';}else if(paused){speechSynthesis.resume();paused=false;listen.textContent='Ⅱ '+d.labels.pause;}else play();});
 stop.addEventListener('click',halt);
 back.addEventListener('click',()=>{halt();reader.hidden=true;list.hidden=false;});
 document.addEventListener('visibilitychange',()=>{if(document.hidden)halt();});
}
document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-ua-reels-reader]').forEach(init));
})();