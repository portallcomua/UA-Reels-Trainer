(function(){
'use strict';
function init(root){
 if(!window.UARtReader||root.dataset.readerReady==='1')return;
 root.dataset.readerReady='1';
 const d=window.UARtReader, list=root.querySelector('.uart-story-list'), reader=root.querySelector('.uart-reader');
 const title=root.querySelector('.uart-reader-title'), level=root.querySelector('.uart-reader-level');
 const guided=root.querySelector('.uart-guided'), clean=root.querySelector('.uart-clean');
 const tabs=root.querySelectorAll('[data-reader-mode]'), back=root.querySelector('.uart-reader-back');
 const prev=root.querySelector('.uart-prev'), next=root.querySelector('.uart-next');
 const listen=root.querySelector('.uart-listen'), stop=root.querySelector('.uart-stop');
 let story=null, index=0, mode='guided', utterance=null;
 function halt(){if(window.speechSynthesis)window.speechSynthesis.cancel();}
 function render(){
  if(!story)return;
  guided.innerHTML='';clean.innerHTML='';
  story.fragments.forEach((f,i)=>{
   const item=document.createElement('section');item.className='uart-reading-fragment'+(i===index?' is-current':'');
   const en=document.createElement('p');en.className='uart-fragment-en';en.textContent=f.en;
   const uk=document.createElement('p');uk.className='uart-fragment-uk';uk.textContent='('+f.uk+')';
   item.append(en,uk);
   if(f.note){const note=document.createElement('p');note.className='uart-fragment-note';note.textContent='Пояснення: '+f.note;item.append(note);}
   guided.append(item);
  });
  const cleanHeading=document.createElement('h4');cleanHeading.textContent='Тепер прочитай той самий текст без підказок';clean.append(cleanHeading);const cleanParagraph=document.createElement('p');cleanParagraph.className='uart-clean-paragraph';cleanParagraph.textContent=story.fragments.map(f=>f.en).join(' ');clean.append(cleanParagraph);
  guided.querySelectorAll('.uart-reading-fragment')[index]?.scrollIntoView({block:'nearest',behavior:'smooth'});
  clean.hidden=mode!=='clean';guided.hidden=mode==='clean';
  tabs.forEach(t=>t.setAttribute('aria-pressed',(t.dataset.readerMode==='guided'?(mode==='guided'):mode==='clean')?'true':'false'));
  prev.disabled=index===0;next.disabled=index>=story.fragments.length-1;
 }
 function speak(text){halt();if(!('speechSynthesis'in window)){alert('Ваш браузер не підтримує озвучення.');return;}
  utterance=new SpeechSynthesisUtterance(text);utterance.lang='en-US';utterance.rate=.88;
  const voices=speechSynthesis.getVoices();const v=voices.find(x=>/^en-US/i.test(x.lang))||voices.find(x=>/^en/i.test(x.lang));if(v)utterance.voice=v;speechSynthesis.speak(utterance);
 }
 list.addEventListener('click',e=>{const b=e.target.closest('[data-story]');if(!b)return;story=d.stories[b.dataset.story];if(!story)return;index=0;mode='guided';list.hidden=true;reader.hidden=false;title.textContent=story.title;level.textContent=story.level+' · '+story.category;render();});
 tabs.forEach(t=>t.addEventListener('click',()=>{mode=t.dataset.readerMode;render();}));
 prev.addEventListener('click',()=>{if(index>0){index--;render();}});
 next.addEventListener('click',()=>{if(index<story.fragments.length-1){index++;render();}});
 listen.addEventListener('click',()=>{const f=story.fragments[index];speak(mode==='guided'?f.en:story.fragments.map(x=>x.en).join(' '));});
 stop.addEventListener('click',halt);
 back.addEventListener('click',()=>{halt();reader.hidden=true;list.hidden=false;});
 root.addEventListener('click',e=>{const b=e.target.closest('[data-speak-fragment]');if(b&&story)speak(story.fragments[Number(b.dataset.speakFragment)].en);});
}
document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-ua-reels-reader]').forEach(init));
})();