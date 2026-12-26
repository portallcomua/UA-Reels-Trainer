(function(){
'use strict';
function init(root){
 if(!window.UARtData||root.dataset.ready==='1')return; root.dataset.ready='1';
 const data=window.UARtData, grid=root.querySelector('.uart-topic-grid'), player=root.querySelector('.uart-player'), scene=root.querySelector('.uart-scene');
 const phraseEl=root.querySelector('.uart-phrase'), counter=root.querySelector('.uart-counter'), label=root.querySelector('.uart-topic-label');
 const play=root.querySelector('.uart-play'), repeat=root.querySelector('.uart-repeat'), next=root.querySelector('.uart-next'), back=root.querySelector('.uart-back'), reveal=root.querySelector('.uart-reveal');
 let topicKey='',phrases=[],index=0,visible=true,playing=false,paused=false,utterance=null,words=[];
 function event(type){const fd=new FormData();fd.append('action','ua_reels_event');fd.append('nonce',data.nonce);fd.append('event',type);fd.append('topic',topicKey);fetch(data.ajaxUrl,{method:'POST',credentials:'same-origin',body:fd}).catch(()=>{});}
 function stop(){playing=false;paused=false;if(window.speechSynthesis)window.speechSynthesis.cancel();phraseEl.querySelectorAll('.active').forEach(x=>x.classList.remove('active'));play.textContent='▶ '+data.labels.play;}
 function render(){
  stop();const phrase=phrases[index]||'';words=phrase.match(/\S+/g)||[];phraseEl.innerHTML='';
  words.forEach((word,i)=>{const span=document.createElement('span');span.className='uart-word';span.textContent=word;span.dataset.index=i;phraseEl.appendChild(span);});
  phraseEl.hidden=!visible;reveal.textContent=visible?data.labels.hide:data.labels.show;
  counter.textContent=(index+1)+' / '+phrases.length;label.textContent=(data.topics[topicKey]||{}).title||topicKey;
  next.disabled=index>=phrases.length-1;
 }
 function speak(){
  if(!('speechSynthesis'in window)){alert('Ваш браузер не підтримує синтез мовлення. Спробуйте Chrome або Edge.');return;}
  stop();utterance=new SpeechSynthesisUtterance(phrases[index]);utterance.lang='en-US';utterance.rate=0.88;utterance.pitch=1;
  const voices=window.speechSynthesis.getVoices();const voice=voices.find(v=>/^en-US/i.test(v.lang))||voices.find(v=>/^en/i.test(v.lang));if(voice)utterance.voice=voice;
  utterance.onstart=()=>{playing=true;paused=false;play.textContent='Ⅱ '+data.labels.pause;};
  utterance.onboundary=e=>{if(e.name!=='word')return;const before=phrases[index].slice(0,e.charIndex);const wi=(before.match(/\S+/g)||[]).length;phraseEl.querySelectorAll('.active').forEach(x=>x.classList.remove('active'));const active=phraseEl.querySelector('[data-index="'+wi+'"]');if(active)active.classList.add('active');};
  utterance.onend=()=>{playing=false;paused=false;phraseEl.querySelectorAll('.active').forEach(x=>x.classList.remove('active'));play.textContent='▶ '+data.labels.play;if(index===phrases.length-1)event('complete');};
  utterance.onerror=()=>{playing=false;play.textContent='▶ '+data.labels.play;};
  window.speechSynthesis.speak(utterance);
 }
 grid.addEventListener('click',e=>{const btn=e.target.closest('[data-topic]');if(!btn)return;topicKey=btn.dataset.topic;const topic=data.topics[topicKey];if(!topic)return;phrases=topic.phrases||[];if(!phrases.length)return;index=0;grid.hidden=true;player.hidden=false;render();event('start');speak();});
 play.addEventListener('click',()=>{if(playing){window.speechSynthesis.pause();playing=false;paused=true;play.textContent='▶ '+data.labels.play;}else if(paused){window.speechSynthesis.resume();playing=true;paused=false;play.textContent='Ⅱ '+data.labels.pause;}else speak();});
 repeat.addEventListener('click',speak);
 next.addEventListener('click',()=>{if(index<phrases.length-1){index++;render();speak();}});
 back.addEventListener('click',()=>{stop();player.hidden=true;grid.hidden=false;});
 reveal.addEventListener('click',()=>{visible=!visible;phraseEl.hidden=!visible;reveal.textContent=visible?data.labels.hide:data.labels.show;});
 document.addEventListener('visibilitychange',()=>{if(document.hidden&&playing)stop();});
}
document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-ua-reels-app]').forEach(init));
})();