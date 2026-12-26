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
 function halt(){if(window.speechSynthesis)window.speechSynthesis.cancel();queue=[];queueIndex=0;paused=false;listen.textContent='▶ '+d.labels.play;}
 function languageOf(part){return /[A-Za-z]/.test(part)?'en-US':'uk-UA';}
 function splitRuns(text){
  const matches=text.match(/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[А-Яа-яЁёІіЇїЄєҐґ0-9]+|[^A-Za-zА-Яа-яЁёІіЇїЄєҐґ0-9]+/g)||[];
  const runs=[];
  matches.forEach(part=>{
   if(!/[A-Za-zА-Яа-яЁёІіЇїЄєҐґ]/.test(part)){if(runs.length)runs[runs.length-1].text+=part;else runs.push({lang:'uk-UA',text:part});return;}
   const lang=/[A-Za-z]/.test(part)?'en-US':'uk-UA',last=runs[runs.length-1];
   if(last&&last.lang===lang)last.text+=part;else runs.push({lang,text:part});
  });
  return runs;
 }
 function speakNext(){
  if(queueIndex>=queue.length){listen.textContent='▶ '+d.labels.play;return;}
  const item=queue[queueIndex++],u=new SpeechSynthesisUtterance(item.text);
  u.lang=item.lang;u.rate=.94;u.pitch=1;
  const voices=speechSynthesis.getVoices()||[];
  const voice=voices.find(v=>v.lang.toLowerCase()===item.lang.toLowerCase())||voices.find(v=>v.lang.toLowerCase().startsWith(item.lang.slice(0,2).toLowerCase()));
  if(voice)u.voice=voice;
  u.onend=speakNext;u.onerror=speakNext;speechSynthesis.speak(u);
 }
 function play(){
  halt();if(!('speechSynthesis'in window)){alert('Ваш браузер не підтримує озвучення.');return;}
  queue=splitRuns(current.text);queueIndex=0;listen.textContent='Ⅱ '+d.labels.pause;speakNext();
 }
 list.addEventListener('click',e=>{
  const card=e.target.closest('[data-scene]');if(!card)return;
  current=d.scenes[card.dataset.scene];if(!current)return;
  title.textContent=current.title;description.textContent=current.description;
  textBox.textContent='';const words=current.text.match(/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[^A-Za-z]+/g)||[current.text];
  words.forEach(part=>{const span=document.createElement('span');span.textContent=part;if(/[A-Za-z]/.test(part))span.className='uart-english-word';textBox.appendChild(span);});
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
