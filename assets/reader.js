(function(){
'use strict';
function init(root){
 if(!window.UARtReader||root.dataset.readerReady==='1')return;
 root.dataset.readerReady='1';
 const d=window.UARtReader,lang=((navigator.languages&&navigator.languages[0])||navigator.language||'uk').toLowerCase().startsWith('en')?'en':'uk';
 const L=lang==='en'?{
  play:'▶ Listen',pause:'Ⅱ Pause',resume:'▶ Continue',stop:'■ Stop',back:'← All stories',
  header:'Read. Listen. Remember.',intro:'Ukrainian and English naturally blend in one story.',
  open:'Read story ↗',foot:d.direction==='en-uk'?'Natural-sounding voices depend on your device. Tap an underlined Ukrainian word to hear it separately.':'Natural-sounding voices depend on your device. Tap an underlined English word to hear it separately.',
  plans:'Access plans',plansIntro:'You can buy a package during the trial or while your current access is active.',
  buy:'Buy package',bonus:'Use bonus balance and buy',confirm:'Confirm your email',confirmText:'We sent you a confirmation link. Check your inbox and spam folder, then refresh this page.',
  expired:'Your learning access has ended',expiredText:'Choose an access package to continue. Your account and learning progress are kept.',
  trial:'Trial access active until ',stories:'MIXED LANGUAGE STORY'
 }:{
  play:'▶ Прослухати',pause:'Ⅱ Пауза',resume:'▶ Продовжити',stop:'■ Зупинити',back:'← Усі історії',
  header:'Читай. Слухай. Запам’ятовуй.',intro:'Українська та English природно переплітаються в одному тексті.',
  open:'Читати історію ↗',foot:d.direction==='en-uk'?'Якість голосу залежить від пристрою. Натисни на підкреслене українське слово, щоб прослухати його окремо.':'Якість голосу залежить від голосів, доступних на пристрої. Натисни на підкреслене англійське слово, щоб прослухати його окремо.',
  plans:'Пакети доступу',plansIntro:'Можна придбати пакет під час trial або активного доступу.',
  buy:'Придбати пакет',bonus:'Використати бонуси та придбати',confirm:'Підтверди email',confirmText:'Ми надіслали лист із посиланням для підтвердження адреси. Перевір пошту та папку «Спам», а потім онови сторінку.',
  expired:'Доступ до навчання завершився',expiredText:'Щоб продовжити навчання, обери пакет доступу. Акаунт і твій навчальний прогрес зберігаються.',
  trial:'Пробний доступ активний до ',stories:'MIXED LANGUAGE STORY'
 };
 const list=root.querySelector('.uart-story-list'),reader=root.querySelector('.uart-reader');
 const scene=reader.querySelector('.uart-scene'),title=root.querySelector('.uart-reader-title'),description=root.querySelector('.uart-scene-description');
 const textBox=root.querySelector('.uart-mixed-text'),back=root.querySelector('.uart-reader-back');
 const listen=root.querySelector('.uart-listen'),stop=root.querySelector('.uart-stop');
 let current=null,currentKey='',queue=[],queueIndex=0,state='idle',activeUtterance=null,activeItem=null,activeChar=0,resumeItem=null,wordUtterance=false;
 const synth=window.speechSynthesis;
 const progress=d.assessment||{};
 function postData(action,values){const body=new URLSearchParams(Object.assign({action,nonce:progress.nonce||''},values));return fetch(progress.ajaxUrl||'',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()}).then(r=>r.json());}
 function saveProgress(event){if(!current||d.guest)return;postData('uart_save_progress',{direction:d.direction,scene:Object.keys(d.scenes).find(k=>d.scenes[k]===current)||'',event}).then(r=>{if(r&&r.success&&r.data&&r.data.progress){const done=Object.values(r.data.progress).filter(x=>x.completed_at).length;const el=root.querySelector('.uart-progress strong'),wrap=root.querySelector('.uart-progress');if(el)el.textContent=done+'/'+Number(wrap&&wrap.dataset.total||10);}}).catch(()=>{});}
 function setButton(){listen.textContent=state==='playing'?L.pause:(state==='paused'?L.resume:L.play);}
 function clearActive(){textBox.querySelectorAll('.uart-speaking').forEach(x=>x.classList.remove('uart-speaking'));}
 function halt(){if(synth)synth.cancel();queue=[];queueIndex=0;state='idle';activeUtterance=null;activeItem=null;activeChar=0;resumeItem=null;wordUtterance=false;clearActive();setButton();}
 function splitRuns(text){
  const re=/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[А-Яа-яЁёІіЇїЄєҐґ0-9]+|[^A-Za-zА-Яа-яЁёІіЇїЄєҐґ0-9]+/g;
  const runs=[];let m;
  while((m=re.exec(text))!==null){
   const part=m[0],letters=/[A-Za-zА-Яа-яЁёІіЇїЄєҐґ]/.test(part);
   const runLang=/[A-Za-z]/.test(part)?'en-US':'uk-UA',last=runs[runs.length-1];
   if(!letters&&last){last.text+=part;last.end=re.lastIndex;continue;}
   if(last&&last.lang===runLang){last.text+=part;last.end=re.lastIndex;}
   else runs.push({lang:runLang,text:part,start:m.index,end:re.lastIndex});
  }
  return runs;
 }
 function chooseVoice(locale){
  const voices=synth.getVoices()||[],prefix=locale.slice(0,2).toLowerCase();
  const matches=voices.filter(v=>String(v.lang||'').toLowerCase().startsWith(prefix));
  if(!matches.length)return null;
  const score=v=>{
   const n=(v.name||'').toLowerCase();let s=0;
   if(/natural|neural|premium|enhanced|online/.test(n))s+=100;
   if(/google|microsoft|apple/.test(n))s+=35;
   if(/compact|espeak|robot|synthetic/.test(n))s-=100;
   if(v.default)s+=4;
   if(v.localService===false)s+=8;
   return s;
  };
  return matches.sort((a,b)=>score(b)-score(a))[0];
 }
 function speakWord(el){
  if(d.guest){showAuthGate();return;}
  if(!synth||!el)return;
  halt();wordUtterance=true;state='playing';
  const u=new SpeechSynthesisUtterance(el.textContent.trim());u.lang=d.direction==='en-uk'?'uk-UA':'en-US';
  const v=chooseVoice(u.lang);if(v)u.voice=v;
  u.rate=.96;u.pitch=1;activeUtterance=u;el.classList.add('uart-speaking');setButton();
  u.onend=()=>{el.classList.remove('uart-speaking');state='idle';activeUtterance=null;wordUtterance=false;setButton();};
  u.onerror=()=>{el.classList.remove('uart-speaking');state='idle';activeUtterance=null;wordUtterance=false;setButton();};
  synth.speak(u);
 }
 function speakNext(){
  if(state!=='playing')return;
  if(queueIndex>=queue.length&&!resumeItem){clearActive();state='idle';activeUtterance=null;setButton();saveProgress('completed');return;}
  const item=resumeItem?(function(){const x=resumeItem;resumeItem=null;return x;})():queue[queueIndex++];activeItem=item;activeChar=0;const u=new SpeechSynthesisUtterance(item.text);
  u.lang=item.lang;u.rate=.98;u.pitch=1;
  const v=chooseVoice(item.lang);if(v)u.voice=v;
  activeUtterance=u;
  u.onboundary=e=>{
   if(e.name!=='word')return;
   activeChar=e.charIndex;const pos=item.start+e.charIndex;clearActive();
   const active=Array.from(textBox.querySelectorAll('[data-start]')).find(el=>pos>=Number(el.dataset.start)&&pos<Number(el.dataset.end));
   if(active)active.classList.add('uart-speaking');
  };
  u.onend=()=>{clearActive();activeItem=null;activeChar=0;if(state==='playing')speakNext();};
  u.onerror=()=>{clearActive();activeItem=null;activeChar=0;if(state==='playing')speakNext();};
  synth.speak(u);
 }
 function play(){
  if(!synth){alert(lang==='en'?'Speech is not supported by this browser.':'Ваш браузер не підтримує озвучення.');return;}
  halt();queue=splitRuns(current.text);queueIndex=0;state='playing';setButton();speakNext();
 }
 function localize(){
  root.querySelector('.uart-reader-head h2').textContent=L.header;
  root.querySelector('.uart-reader-head p').textContent=L.intro;
  root.querySelector('.uart-reader-kicker').textContent='UA REELS TRAINER';
  root.querySelector('.uart-reader-back').textContent=L.back;
  root.querySelector('.uart-reader-footnote').textContent=L.foot;
  root.querySelectorAll('.uart-card-open').forEach(x=>x.textContent=L.open);
  root.querySelector('.uart-reader-toolbar .uart-reader-kicker').textContent=L.stories;
  const offer=root.parentElement.querySelector('.uart-plan-offer');
  if(offer){const h=offer.querySelector('h3'),p=offer.querySelector('.uart-accordion-content>p');if(h)h.textContent=L.plans;if(p)p.textContent=L.plansIntro;}
  root.parentElement.querySelectorAll('.uart-plan-card .uart-button:not(.uart-button-light)').forEach(x=>x.textContent=L.buy);
  root.parentElement.querySelectorAll('.uart-plan-card .uart-button-light').forEach(x=>x.textContent=L.bonus);
  const locked=root.parentElement.querySelector('.uart-reader-locked');
  if(locked&&locked.querySelector('h2')&&locked.querySelector('h2').textContent.includes('Підтверди')){locked.querySelector('h2').textContent=L.confirm;locked.querySelector('p').textContent=L.confirmText;}
  else if(locked&&locked.querySelector('h2')){locked.querySelector('h2').textContent=L.expired;locked.querySelector('p').textContent=L.expiredText;}
 }
 function showAuthGate(){
  const gate=root.querySelector('.uart-auth-gate');if(!gate)return;
  const expired=d.accessState==='expired';
  const regEl=gate.querySelector('.uart-auth-register'),loginEl=gate.querySelector('.uart-auth-login'),plans=gate.querySelector('.uart-expired-plans');
  if(regEl)regEl.hidden=expired;if(loginEl)loginEl.hidden=expired;if(plans)plans.hidden=!expired;
  const returnUrl=new URL(window.location.href);returnUrl.searchParams.set('uart_scene',currentKey);returnUrl.searchParams.set('uart_direction',d.direction);
  const registerReturn=new URL(returnUrl.toString());registerReturn.searchParams.set('uart_trainer_register','1');
  const register=new URL(d.registerUrl,window.location.origin);register.searchParams.set('redirect_to',registerReturn.toString());
  const login=new URL(d.loginUrl,window.location.origin);login.searchParams.set('redirect_to',returnUrl.toString());
  gate.querySelector('.uart-auth-register').href=register.toString();gate.querySelector('.uart-auth-login').href=login.toString();gate.hidden=false;
 }
 localize();
 const authGate=root.querySelector('.uart-auth-gate');if(authGate){authGate.addEventListener('click',e=>{if(e.target===authGate||e.target.closest('.uart-auth-close'))authGate.hidden=true;});}
 const expiredPlans=root.querySelector('.uart-expired-plans');if(expiredPlans)expiredPlans.addEventListener('click',()=>{const gate=root.querySelector('.uart-auth-gate');if(gate)gate.hidden=true;});
 const assessGate=root.querySelector('.uart-assessment-gate');if(assessGate)assessGate.addEventListener('click',()=>{if(d.guest)showAuthGate();});
 list.addEventListener('click',e=>{
  const word=e.target.closest('.uart-english-word');
  if(word){e.preventDefault();e.stopPropagation();speakWord(word);return;}
  const card=e.target.closest('[data-scene]');if(!card)return;
  current=d.scenes[card.dataset.scene];if(!current)return;currentKey=card.dataset.scene;
  saveProgress('opened');
  title.textContent=current.title;description.textContent=current.description;textBox.textContent='';
  const re=/[A-Za-z]+(?:['’][A-Za-z]+)*(?:-[A-Za-z]+)*|[А-Яа-яЁёІіЇїЄєҐґ0-9]+|[^A-Za-zА-Яа-яЁёІіЇїЄєҐґ0-9]+/g;
  let m;while((m=re.exec(current.text))!==null){
   const span=document.createElement('span');span.textContent=m[0];span.dataset.start=m.index;span.dataset.end=re.lastIndex;
   if((d.direction==='en-uk'?/[А-Яа-яЁёІіЇїЄєҐґ]/:/[A-Za-z]/).test(m[0])){span.className='uart-english-word';span.tabIndex=0;span.setAttribute('role','button');span.title=lang==='en'?'Tap to hear this word':'Натисни, щоб прослухати слово';}
   textBox.appendChild(span);
  }
  scene.className='uart-scene uart-theme-'+current.theme;list.hidden=true;reader.hidden=false;root.classList.add('uart-reading-active');document.body.classList.add('uart-reader-open');halt();
 });
 textBox.addEventListener('click',e=>{const word=e.target.closest('.uart-english-word');if(word)speakWord(word);});
 textBox.addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.classList.contains('uart-english-word')){e.preventDefault();speakWord(e.target);}});
 listen.addEventListener('click',()=>{
  if(d.guest){showAuthGate();return;}
  if(state==='paused'){state='playing';setButton();speakNext();return;}
  if(state==='playing'){if(activeItem){const remaining=activeItem.text.slice(activeChar);if(remaining.trim())resumeItem={lang:activeItem.lang,text:remaining,start:activeItem.start+activeChar,end:activeItem.end};}if(synth)synth.cancel();activeUtterance=null;activeItem=null;state='paused';clearActive();setButton();return;}
  if(wordUtterance){synth.cancel();wordUtterance=false;}
  play();
 });
 stop.addEventListener('click',()=>{if(d.guest){showAuthGate();return;}halt();});
 back.addEventListener('click',()=>{halt();reader.hidden=true;list.hidden=false;root.classList.remove('uart-reading-active');document.body.classList.remove('uart-reader-open');});
 document.addEventListener('visibilitychange',()=>{if(document.hidden&&state==='playing'){synth.pause();state='paused';setButton();}});
 if(synth)synth.onvoiceschanged=()=>{chooseVoice('uk-UA');chooseVoice('en-US');};
 const assessmentBox=root.querySelector('.uart-assessment');
 if(assessmentBox){
  const answer=assessmentBox.querySelector('.uart-assessment-answer'),submit=assessmentBox.querySelector('.uart-assessment-submit'),mic=assessmentBox.querySelector('.uart-assessment-mic'),status=assessmentBox.querySelector('.uart-assessment-status'),result=assessmentBox.querySelector('.uart-assessment-result');
  const mark=assessmentBox.querySelector('.uart-mark-complete');
  if(mark)mark.addEventListener('click',()=>{saveProgress('completed');status.textContent=lang==='en'?'Lesson marked complete.':'Урок позначено пройденим.';});
  submit.addEventListener('click',()=>{
   if(!current||answer.value.trim().length<20){status.textContent=lang==='en'?'Please write or dictate a fuller retelling.':'Напиши або надиктуй повніший переказ (щонайменше кілька речень).';return;}
   submit.disabled=true;status.textContent=lang==='en'?'AI is reviewing the meaning of your retelling…':'AI перевіряє, чи збережено зміст історії…';result.hidden=true;
   postData('uart_assess_answer',{direction:d.direction,scene:Object.keys(d.scenes).find(k=>d.scenes[k]===current)||'',story:current.text,answer:answer.value}).then(data=>{
    if(!data||!data.success)throw new Error(data&&data.data&&data.data.message?data.data.message:'Assessment unavailable.');
    const r=data.data.result;result.textContent='';
    const score=document.createElement('strong');score.className='uart-assessment-score';score.textContent=r.score+'/100';result.appendChild(score);
    [['strengths',lang==='en'?'What you understood':'Що вдалося'],['omissions',lang==='en'?'What was missing':'Що пропущено'],['recommendations',lang==='en'?'What to practise':'Що повторити']].forEach(([key,label])=>{
     const h=document.createElement('h4');h.textContent=label;result.appendChild(h);const ul=document.createElement('ul');(r[key]||[]).forEach(item=>{const li=document.createElement('li');li.textContent=item;ul.appendChild(li);});if(!ul.children.length){const li=document.createElement('li');li.textContent='—';ul.appendChild(li);}result.appendChild(ul);
    });
    saveProgress('completed');status.textContent=lang==='en'?'Assessment saved to your learning history.':'Результат збережено в історії навчання.';result.hidden=false;
   }).catch(err=>{status.textContent=err.message;}).finally(()=>{submit.disabled=false;});
  });
  const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
  if(!SR){mic.disabled=true;mic.title=lang==='en'?'Speech recognition is not supported here. Use the text field.':'Розпізнавання мовлення не підтримується. Скористайся текстовим полем.';}
  else{mic.addEventListener('click',()=>{
   const recognition=new SR();recognition.lang=d.direction==='uk-en'?'uk-UA':'en-US';recognition.interimResults=false;recognition.maxAlternatives=1;
   mic.disabled=true;status.textContent=lang==='en'?'Listening…':'Слухаю…';
   recognition.onresult=e=>{const heard=e.results[0][0].transcript;answer.value=(answer.value.trim()?answer.value.trim()+' ':'')+heard;status.textContent=lang==='en'?'Speech added to the text field.':'Розпізнаний текст додано до поля відповіді.';};
   recognition.onerror=()=>{status.textContent=lang==='en'?'Could not recognize speech. You can type instead.':'Не вдалося розпізнати мовлення. Можна ввести відповідь текстом.';};
   recognition.onend=()=>{mic.disabled=false;};recognition.start();
  });}
 }
 if(d.startScene){const selected=list.querySelector('[data-scene="'+d.startScene+'"]');if(selected)selected.click();}
}
document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-ua-reels-reader]').forEach(init));
})();