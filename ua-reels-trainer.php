<?php
/**
 * Plugin Name: Mixed Language Reels Trainer (UA/EN)
 * Description: Інтерактивний тренажер змішаного читання та аудіювання у стилі Reels без платних API. Шорткод: [mixed_lang_reels]
 * Version: 1.0
 * Author: Custom Dev
 */

if (!defined('ABSPATH')) exit;

add_shortcode('mixed_lang_reels', 'mlr_render_shortcode');

function mlr_render_shortcode() {
    ob_start();
    ?>
    <style>
        .mlr-container {
            max-width: 420px;
            margin: 20px auto;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f8f9fa;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.08);
        }
        .mlr-title {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 15px;
            text-align: center;
            color: #1a1a1a;
        }
        .mlr-topics {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 15px;
        }
        .mlr-topic-btn {
            padding: 10px;
            border: 2px solid #e0e0e0;
            background: #fff;
            border-radius: 10px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.2s;
            color: #333;
        }
        .mlr-topic-btn.active {
            border-color: #0073aa;
            background: #eef7fc;
            color: #0073aa;
        }
        .mlr-custom-box {
            display: none;
            margin-bottom: 15px;
        }
        .mlr-custom-box textarea {
            width: 100%;
            height: 80px;
            padding: 10px;
            border-radius: 10px;
            border: 1px solid #ccc;
            font-size: 14px;
            box-sizing: border-box;
            resize: vertical;
        }
        .mlr-direction {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            background: #fff;
            padding: 10px 15px;
            border-radius: 10px;
            border: 1px solid #e0e0e0;
        }
        .mlr-direction select {
            border: none;
            font-weight: 600;
            font-size: 14px;
            background: transparent;
            cursor: pointer;
            outline: none;
        }
        .mlr-start-btn {
            width: 100%;
            padding: 14px;
            background: #0073aa;
            color: #fff;
            border: none;
            border-radius: 12px;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s;
        }
        .mlr-start-btn:hover {
            background: #005a87;
        }

        /* Екран плеєра (Reels формат) */
        .mlr-player {
            display: none;
            position: relative;
            width: 100%;
            height: 620px;
            border-radius: 16px;
            overflow: hidden;
            background: #111;
            box-shadow: 0 12px 30px rgba(0,0,0,0.25);
        }
        .mlr-bg-video {
            position: absolute;
            top: 0; left: 0;
            width: 100%; height: 100%;
            object-fit: cover;
            filter: brightness(0.75);
        }
        .mlr-card-overlay {
            position: relative;
            z-index: 2;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .mlr-text-card {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(6px);
            border-radius: 16px;
            padding: 22px;
            width: 100%;
            box-sizing: border-box;
            box-shadow: 0 8px 20px rgba(0,0,0,0.2);
            color: #111;
        }
        .mlr-card-header {
            font-size: 18px;
            font-weight: 800;
            margin-bottom: 12px;
            color: #000;
        }
        .mlr-card-body {
            font-size: 17px;
            line-height: 1.55;
            font-weight: 500;
        }
        .mlr-word-foreign {
            font-weight: 800;
            color: #005a87;
            background: rgba(0, 115, 170, 0.1);
            padding: 1px 4px;
            border-radius: 4px;
        }
        .mlr-word-speaking {
            background: #ffeb3b !important;
            color: #000 !important;
            transition: background 0.1s;
        }
        .mlr-cta-badge {
            margin-top: 14px;
            background: rgba(255, 255, 255, 0.95);
            padding: 10px 16px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            text-align: center;
            color: #222;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        .mlr-controls {
            position: absolute;
            bottom: 20px;
            left: 20px;
            right: 20px;
            z-index: 3;
            display: flex;
            gap: 10px;
        }
        .mlr-ctrl-btn {
            flex: 1;
            padding: 12px;
            border: none;
            border-radius: 10px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            background: rgba(255,255,255,0.9);
            color: #111;
        }
        .mlr-ctrl-btn.primary {
            background: #0073aa;
            color: #fff;
        }
    </style>

    <div class="mlr-container" id="mlr-app">
        <!-- Екран налаштувань -->
        <div id="mlr-setup-screen">
            <div class="mlr-title">Оберіть тему для тренування</div>
            
            <div class="mlr-topics">
                <button type="button" class="mlr-topic-btn active" data-topic="business">💼 Бізнес</button>
                <button type="button" class="mlr-topic-btn" data-topic="travel">✈️ Подорож</button>
                <button type="button" class="mlr-topic-btn" data-topic="family">🏡 Родина</button>
                <button type="button" class="mlr-topic-btn" data-topic="custom">✍️ Свій варіант</button>
            </div>

            <div class="mlr-custom-box" id="mlr-custom-box">
                <textarea id="mlr-custom-text" placeholder="Введіть ваш текст українською або англійською мовою (до 300 символів)..."></textarea>
            </div>

            <div class="mlr-direction">
                <span>Напрямок перекладу:</span>
                <select id="mlr-lang-dir">
                    <option value="uk-en">Укр ➔ Англ (вставки)</option>
                    <option value="en-uk">Англ ➔ Укр (вставки)</option>
                </select>
            </div>

            <button type="button" class="mlr-start-btn" id="mlr-start-btn">▶ Запустити</button>
        </div>

        <!-- Екран програвання Reels -->
        <div class="mlr-player" id="mlr-player-screen">
            <video class="mlr-bg-video" id="mlr-video" autoplay loop muted playsinline></video>
            
            <div class="mlr-card-overlay">
                <div class="mlr-text-card">
                    <div class="mlr-card-header" id="mlr-card-title">Заголовок</div>
                    <div class="mlr-card-body" id="mlr-card-text"></div>
                </div>
                <div class="mlr-cta-badge" id="mlr-card-footer">
                    Вивчено нових слів: <span id="mlr-words-count">0</span>
                </div>
            </div>

            <div class="mlr-controls">
                <button type="button" class="mlr-ctrl-btn" id="mlr-back-btn">← Назад</button>
                <button type="button" class="mlr-ctrl-btn primary" id="mlr-repeat-btn">🔄 Повторити</button>
            </div>
        </div>
    </div>

    <script>
    (function() {
        // База готових заготовок (фонові відео з безкоштовного Pexels CDN)
        const presets = {
            business: {
                video: 'https://pexels.com',
                'uk-en': {
                    title: 'Легкий спосіб вивчити business English',
                    tokens: [
                        {t: 'Кожен', l: 'uk'}, {t: 'success', l: 'en'}, {t: 'починається з правильної', l: 'uk'},
                        {t: 'strategy.', l: 'en'}, {t: 'Сьогодні ми маємо важливий', l: 'uk'}, {t: 'meeting', l: 'en'},
                        {t: 'з клієнтами, щоб обговорити новий', l: 'uk'}, {t: 'project', l: 'en'}, {t: 'та збільшити наш', l: 'uk'},
                        {t: 'income.', l: 'en'}, {t: 'Головне — не боятися приймати', l: 'uk'}, {t: 'decisions', l: 'en'},
                        {t: 'та впевнено рухатися до', l: 'uk'}, {t: 'goal.', l: 'en'}
                    ]
                },
                'en-uk': {
                    title: 'Easy way to learn українську для бізнесу',
                    tokens: [
                        {t: 'Every', l: 'en'}, {t: 'успіх', l: 'uk'}, {t: 'starts with a clear', l: 'en'},
                        {t: 'стратегія.', l: 'uk'}, {t: 'Today we have an important', l: 'en'}, {t: 'зустріч', l: 'uk'},
                        {t: 'with clients to discuss a new', l: 'en'}, {t: 'проєкт', l: 'uk'}, {t: 'and grow our', l: 'en'},
                        {t: 'дохід.', l: 'uk'}, {t: 'Never be afraid to make bold', l: 'en'}, {t: 'рішення.', l: 'uk'}
                    ]
                }
            },
            travel: {
                video: 'https://pexels.com',
                'uk-en': {
                    title: 'Англійська для travel за 15 секунд',
                    tokens: [
                        {t: 'Коли ти купуєш', l: 'uk'}, {t: 'ticket', l: 'en'}, {t: 'на літак, починається справжня', l: 'uk'},
{t: 'adventure.', l: 'en'}, {t: 'Не забудь перевірити свій', l: 'uk'}, {t: 'passport', l: 'en'},
{t: 'перед виходом з', l: 'uk'}, {t: 'hotel.', l: 'en'}, {t: 'Нові', l: 'uk'}, {t: 'countries', l: 'en'},
{t: 'завжди відкривають неймовірний', l: 'uk'}, {t: 'world', l: 'en'}, {t: 'навколо нас.', l: 'uk'}
]
},
'en-uk': {
title: 'Ukrainian for подорожей in 15 seconds',
tokens: [
{t: 'When you buy a', l: 'en'}, {t: 'квиток', l: 'uk'}, {t: 'for a plane, a real', l: 'en'},
{t: 'пригода', l: 'uk'}, {t: 'begins. Do not forget to check your', l: 'en'}, {t: 'паспорт', l: 'uk'},
{t: 'before leaving the', l: 'en'}, {t: 'готель.', l: 'uk'}, {t: 'New', l: 'en'}, {t: 'країни', l: 'uk'},
{t: 'always open an amazing', l: 'en'}, {t: 'світ.', l: 'uk'}
]
}
},
family: {
video: 'pexels.com',
'uk-en': {
title: 'Сімейна лексика без зубріння',
tokens: [
{t: 'Теплий вечір у колі', l: 'uk'}, {t: 'family', l: 'en'}, {t: '— це найкращий', l: 'uk'},
{t: 'time', l: 'en'}, {t: 'у житті. Коли', l: 'uk'}, {t: 'parents', l: 'en'}, {t: 'і діти збираються', l: 'uk'},
{t: 'together', l: 'en'}, {t: 'за одним столом, у домі панує', l: 'uk'}, {t: 'love', l: 'en'},
{t: 'та щира', l: 'uk'}, {t: 'support.', l: 'en'}
]
},
'en-uk': {
title: 'Family words українською легко',
tokens: [
{t: 'A warm evening with', l: 'en'}, {t: 'родина', l: 'uk'}, {t: 'is the best', l: 'en'},
{t: 'час', l: 'uk'}, {t: 'in life. When', l: 'en'}, {t: 'батьки', l: 'uk'}, {t: 'and kids gather', l: 'en'},
{t: 'разом', l: 'uk'}, {t: 'at one table, the house is filled with', l: 'en'}, {t: 'любов', l: 'uk'},
{t: 'and true', l: 'en'}, {t: 'підтримка.', l: 'uk'}
]
}
}
};
let selectedTopic = 'business';
let currentTokens = [];
let isSpeaking = false;
// Вибір теми
document.querySelectorAll('.mlr-topic-btn').forEach(btn => {
btn.addEventListener('click', function() {
document.querySelectorAll('.mlr-topic-btn').forEach(b => b.classList.remove('active'));
this.classList.add('active');
selectedTopic = this.dataset.topic;
document.getElementById('mlr-custom-box').style.display = (selectedTopic === 'custom') ? 'block' : 'none';
});
});
// Безкоштовний переклад слів для власного тексту користувача (MyMemory API без ключа)
async function buildCustomTokens(text, dir) {
const words = text.trim().split(/\s+/);
const [baseLang, targetLang] = dir.split('-');
let tokens = [];
let translatedCount = 0;
for (let i = 0; i < words.length; i++) {
let rawWord = words[i];
let cleanWord = rawWord.replace(/[.,!?;:()"]/g, '');
let punct = rawWord.replace(cleanWord, '');
// Перекладаємо кожне 3-тє слово, якщо воно довше 3 букв
if (i > 0 && i % 3 === 0 && cleanWord.length > 3 && translatedCount < 12) {
try {
const res = await fetch(https://translated.net{encodeURIComponent(cleanWord)}&langpair=${baseLang}|${targetLang});
const data = await res.json();
let trans = data.responseData.translatedText.split(' ')[0].toLowerCase();
trans = trans.replace(/[.,!?;:()"]/g, '');
if (trans && trans !== cleanWord.toLowerCase()) {
tokens.push({t: trans + punct, l: targetLang});
translatedCount++;
continue;
}
} catch (e) {}
}
tokens.push({t: rawWord, l: baseLang});
}
return tokens;
}
// Озвучення тексту по черзі (з перемиканням мови голосу!)
function speakTokens(tokens) {
window.speechSynthesis.cancel();
isSpeaking = true;
let index = 0;
function speakNext() {
if (!isSpeaking || index >= tokens.length) {
document.querySelectorAll('.mlr-word-speaking').forEach(el => el.classList.remove('mlr-word-speaking'));
return;
}
// Підсвічування поточного фрагмента
document.querySelectorAll('.mlr-word-speaking').forEach(el => el.classList.remove('mlr-word-speaking'));
const spanEl = document.getElementById('mlr-tok-' + index);
if (spanEl) spanEl.classList.add('mlr-word-speaking');
const item = tokens[index];
const utterance = new SpeechSynthesisUtterance(item.t);
utterance.lang = (item.l === 'en') ? 'en-US' : 'uk-UA';
utterance.rate = 0.95;
utterance.onend = function() {
index++;
speakNext();
};
utterance.onerror = function() {
index++;
speakNext();
};
window.speechSynthesis.speak(utterance);
}
speakNext();
}
// Кнопка Запустити
document.getElementById('mlr-start-btn').addEventListener('click', async function() {
const btn = this;
const dir = document.getElementById('mlr-lang-dir').value;
const [baseLang, targetLang] = dir.split('-');
let videoUrl = 'pexels.com'; // Ліс за замовчуванням
let title = 'Твій персональний тренажер';
if (selectedTopic === 'custom') {
const customText = document.getElementById('mlr-custom-text').value.trim();
if (!customText) {
alert('Будь ласка, введіть текст!');
return;
}
btn.disabled = true;
btn.innerText = '⏳ Готуємо текст...';
currentTokens = await buildCustomTokens(customText, dir);
btn.disabled = false;
btn.innerText = '▶ Запустити';
} else {
const preset = presets[selectedTopic];
videoUrl = preset.video;
title = preset[dir].title;
currentTokens = preset[dir].tokens;
}
// Рендер картки
document.getElementById('mlr-card-title').innerText = title;
const bodyEl = document.getElementById('mlr-card-text');
bodyEl.innerHTML = '';
let foreignCount = 0;
currentTokens.forEach((tok, idx) => {
const span = document.createElement('span');
span.id = 'mlr-tok-' + idx;
span.innerText = tok.t + ' ';
if (tok.l === targetLang) {
span.className = 'mlr-word-foreign';
foreignCount++;
}
bodyEl.appendChild(span);
});
document.getElementById('mlr-words-count').innerText = foreignCount;
// Запуск відео та перемикання екранів
const videoEl = document.getElementById('mlr-video');
videoEl.src = videoUrl;
document.getElementById('mlr-setup-screen').style.display = 'none';
document.getElementById('mlr-player-screen').style.display = 'block';
speakTokens(currentTokens);
});
// Кнопка Повторити
document.getElementById('mlr-repeat-btn').addEventListener('click', function() {
const videoEl = document.getElementById('mlr-video');
videoEl.currentTime = 0;
videoEl.play();
speakTokens(currentTokens);
});
// Кнопка Назад
document.getElementById('mlr-back-btn').addEventListener('click', function() {
isSpeaking = false;
window.speechSynthesis.cancel();
document.getElementById('mlr-video').pause();
document.getElementById('mlr-player-screen').style.display = 'none';
document.getElementById('mlr-setup-screen').style.display = 'block';
});
})();

<?php
return ob_get_clean();
}