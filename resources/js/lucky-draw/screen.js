// Lucky draw TV screen. Polls the draw's state once a second and plays whatever the operator
// pressed in the admin (start, stop, remove, shuffle, winners). The winner always comes from the
// server; the drum only animates towards it. Only masked phones ever reach this page.
import { gsap } from 'gsap';

const C = window.__DRAW__;
const T = C.i18n;
const $ = (s) => document.querySelector(s);
const t = (key, params = {}) => Object.entries(params).reduce((s, [k, v]) => s.replaceAll(':' + k, v), T[key] ?? key);
const ticketNo = (n) => '\u2066№ ' + n + '\u2069'; // isolated so it reads "№ 2" in Arabic too
const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;

const stage = $('#ld');
const card = $('#ldCard');
const veil = $('#ldVeil');
const stamp = $('#ldStamp');
const board = $('#ldBoard');

let names = [];
let seq = null;
let first = true;
let landing = null; // the winner being landed: kept off the strip until revealed

// ── Drum ──────────────────────────────────────────────────────────────────────
// `p` is the drum position in rows; each frame, 7 row elements show the names around it.
const SLOTS = 7;
const IDLE_SPEED = 0.6;
const FAST_SPEED = 16;
const drum = { p: 0, speed: IDLE_SPEED, forced: new Map() };

const rows = Array.from({ length: SLOTS }, () => {
    const el = document.createElement('div');
    el.className = 'ld-row';
    el.innerHTML = '<div class="ld-row-in"><b></b><span dir="ltr"></span></div>';
    $('#ldDrum').append(el);
    return el;
});
const rowInners = rows.map((el) => el.firstElementChild);

function entryAt(i) {
    if (drum.forced.has(i)) return drum.forced.get(i);
    return names.length ? names[((i % names.length) + names.length) % names.length] : null;
}

function renderDrum() {
    const base = Math.floor(drum.p);
    const frac = drum.p - base;
    const half = (SLOTS - 1) / 2;

    rows.forEach((el, k) => {
        const i = base + k - half;
        const off = k - half - frac;
        const a = Math.abs(off);

        if (el._i !== i) {
            const e = entryAt(i);
            el._i = i;
            el.querySelector('b').textContent = e?.name ?? '';
            el.querySelector('span').textContent = e?.phone ?? '';
        }
        el.style.transform = `translate(-50%, -50%) translateY(${off * 100}%) rotateX(${-off * 15}deg) scale(${Math.max(0.55, 1.2 - a * 0.28)})`;
        el.style.opacity = Math.max(0, 1 - a * 0.36);
        el.classList.toggle('is-center', a < 0.5);
    });
}

function redrawRows() {
    rows.forEach((el) => (el._i = null));
}

gsap.ticker.add((time, deltaMs) => {
    drum.p += drum.speed * (deltaMs / 1000);
    stage.classList.toggle('is-fast', drum.speed > 4);
    renderDrum();
});

function setSpeed(speed, duration = 1) {
    gsap.to(drum, { speed, duration: reduced ? 0.2 : duration, ease: speed > drum.speed ? 'power2.in' : 'power2.out', overwrite: true });
}

// Slows the drum onto the winner: the winner is placed far enough ahead that the deceleration
// starts at about the current speed, so the roll never visibly jumps.
function land(winner) {
    const duration = reduced ? 0.6 : 4.5;
    const target = Math.ceil(drum.p + Math.max(12, (drum.speed * duration) / 4));

    gsap.killTweensOf(drum);
    drum.speed = 0;
    drum.forced.clear();
    drum.forced.set(target, winner);
    redrawRows();

    return new Promise((resolve) => gsap.to(drum, { p: target, duration, ease: 'power4.out', onComplete: resolve }));
}

// ── Winner ticket ─────────────────────────────────────────────────────────────
// Shrinks the name until it fits. Compares the text's own width (a Range) with the box: scrollWidth
// misses centred overflow, and both rects share the card's GSAP scale so the ratio stays right mid-tween.
function fitName(el) {
    el.style.fontSize = '';
    const text = document.createRange();
    text.selectNodeContents(el);
    let size = parseFloat(getComputedStyle(el).fontSize);
    while (text.getBoundingClientRect().width > el.getBoundingClientRect().width * 0.95 && size > 24) {
        size *= 0.92;
        el.style.fontSize = size + 'px';
    }
}

function fillCard(w, prizeNo) {
    card.querySelector('.ld-card-stub').textContent = ticketNo(prizeNo);
    $('#ldCardPrize').textContent = w.prize;
    $('#ldCardName').textContent = w.name;
    $('#ldCardPhone').textContent = w.phone;
    $('#ldCardCheer').textContent = t('congrats');
    stamp.textContent = t('winner');
    stamp.classList.remove('is-absent');
    gsap.set(card, { clearProps: 'y,rotation' });
    veil.hidden = card.hidden = false;
    fitName($('#ldCardName'));
}

function reveal(w, prizeNo, celebrate) {
    fillCard(w, prizeNo);
    if (!celebrate) {
        gsap.set(card, { xPercent: -50, yPercent: -50, scale: 1, opacity: 1 });
        gsap.set(stamp, { scale: 1, opacity: 0.92, rotation: -10 });
        return;
    }

    gsap.timeline()
        .fromTo(veil, { opacity: 0 }, { opacity: 1, duration: 0.4 })
        .fromTo(card, { xPercent: -50, yPercent: -50, scale: 0.35, opacity: 0 }, { scale: 1, opacity: 1, duration: 0.7, ease: 'back.out(1.7)' }, 0)
        .fromTo(stamp, { scale: 3.4, opacity: 0, rotation: -32 }, { scale: 1, opacity: 0.92, rotation: -10, duration: 0.32, ease: 'power4.in' }, '+=0.45')
        .add(() => {
            if (!reduced) gsap.fromTo(stage, { x: -14 }, { x: 0, duration: 0.6, ease: 'elastic.out(1, 0.25)' });
            confetti();
            applause();
        });
}

function removed(w, prizeNo, animate) {
    if (card.hidden) reveal(w, prizeNo, false);
    stamp.textContent = t('absent_stamp');
    stamp.classList.add('is-absent');
    $('#ldCardCheer').textContent = '';
    $('#ldStatus').textContent = t('absent');

    if (!animate) return;
    gsap.timeline()
        .fromTo(stamp, { scale: 3, opacity: 0, rotation: 20 }, { scale: 1, opacity: 0.92, rotation: -6, duration: 0.3, ease: 'power4.in' })
        .to(card, { y: '120vh', rotation: 16, duration: 1, ease: 'power2.in' }, '+=1.6')
        .to(veil, { opacity: 0, duration: 0.5 }, '<0.4')
        .add(() => {
            hideOverlays();
            setSpeed(IDLE_SPEED);
        });
}

function hideOverlays() {
    veil.hidden = card.hidden = board.hidden = true;
    gsap.set([veil, card], { clearProps: 'opacity,y,rotation' });
}

// The heavy weight can arrive after the name was sized: fit again whenever a font finishes loading.
document.fonts.addEventListener('loadingdone', () => card.hidden || fitName($('#ldCardName')));

// ── Effects ───────────────────────────────────────────────────────────────────
function confetti() {
    if (reduced) return;
    const box = $('#ldConfetti');
    const css = getComputedStyle(document.documentElement);
    const colors = ['--paper', '--brand', '--brand-hi', '--brass', '--stamp'].map((v) => css.getPropertyValue(v).trim() || '#f3e6c8');

    for (let n = 0; n < 160; n++) {
        const bit = document.createElement('i');
        bit.style.background = colors[n % colors.length];
        bit.style.left = gsap.utils.random(0, 100) + 'vw';
        box.append(bit);
        gsap.fromTo(bit,
            { y: '-10vh', rotation: gsap.utils.random(0, 360), rotationX: gsap.utils.random(0, 360) },
            {
                y: '110vh', x: gsap.utils.random(-12, 12) + 'vw', rotation: '+=' + gsap.utils.random(360, 900), rotationX: '+=720',
                duration: gsap.utils.random(2.8, 5.5), delay: gsap.utils.random(0, 0.9), ease: 'power1.in',
                onComplete: () => bit.remove(),
            });
    }
}

function shuffleFx() {
    names = gsap.utils.shuffle(names.slice());
    gsap.timeline()
        .to(rowInners, {
            x: () => gsap.utils.random(-45, 45) + 'vw', y: () => gsap.utils.random(-20, 20) + 'vh',
            rotation: () => gsap.utils.random(-40, 40), opacity: 0,
            duration: reduced ? 0.1 : 0.5, stagger: 0.04, ease: 'power2.in',
        })
        .add(() => {
            drum.p += 23;
            redrawRows();
            loadNames();
        })
        .to(rowInners, { x: 0, y: 0, rotation: 0, opacity: 1, duration: reduced ? 0.1 : 0.7, stagger: 0.05, ease: 'back.out(1.4)' });
}

function showBoard(winners, animate) {
    hideOverlays();
    const list = $('#ldBoardList');
    list.replaceChildren(...winners.map((w, i) => {
        const li = document.createElement('li');
        li.innerHTML = '<span></span><div><small></small><b></b><em dir="ltr"></em></div>';
        li.querySelector('span').textContent = ticketNo(i + 1);
        li.querySelector('small').textContent = w.prize;
        li.querySelector('b').textContent = w.name;
        li.querySelector('em').textContent = w.phone;
        return li;
    }));
    board.hidden = false;
    if (animate) {
        gsap.fromTo(board, { opacity: 0 }, { opacity: 1, duration: 0.4 });
        gsap.fromTo(list.children, { y: '6vh', opacity: 0 }, { y: 0, opacity: 1, duration: 0.6, stagger: 0.12, ease: 'back.out(1.5)', delay: 0.2 });
    }
}

// ── Applause: the sound uploaded in General Settings (or public/sounds/applause.mp3), otherwise synthesised
let audio = null;
const recording = new Audio(C.applause);
let hasRecording = false;
recording.preload = 'auto';
recording.addEventListener('canplaythrough', () => (hasRecording = true), { once: true });

function unlockSound() {
    audio ??= new (window.AudioContext || window.webkitAudioContext)();
    audio.resume();
    recording.load();
}

function applause() {
    if (hasRecording) {
        recording.currentTime = 0;
        recording.play().catch(() => {});
        return;
    }
    if (audio) clapping(audio, 5);
}

// A crowd of ~30 people, each clapping 3-4.5 times a second at their own pitch: every clap is a
// few milliseconds of band-passed noise. The whole crowd swells in and fades out.
function clapping(ctx, seconds) {
    const len = Math.floor(ctx.sampleRate * 0.05);
    const clap = ctx.createBuffer(1, len, ctx.sampleRate);
    const data = clap.getChannelData(0);
    for (let i = 0; i < len; i++) data[i] = (Math.random() * 2 - 1) * Math.exp(-i / (ctx.sampleRate * 0.009));

    const now = ctx.currentTime;
    const out = ctx.createGain();
    out.gain.setValueAtTime(0, now);
    out.gain.linearRampToValueAtTime(0.8, now + 0.5);
    out.gain.setValueAtTime(0.8, now + seconds - 1.8);
    out.gain.linearRampToValueAtTime(0, now + seconds);
    out.connect(ctx.destination);

    for (let person = 0; person < 30; person++) {
        const filter = ctx.createBiquadFilter();
        filter.type = 'bandpass';
        filter.frequency.value = 800 + Math.random() * 2000;
        filter.Q.value = 1.1;
        const gain = ctx.createGain();
        gain.gain.value = 0.18 + Math.random() * 0.25;
        filter.connect(gain).connect(out);

        const rate = 3 + Math.random() * 1.5;
        for (let at = Math.random() * 0.4; at < seconds; at += (1 / rate) * (0.85 + Math.random() * 0.3)) {
            const src = ctx.createBufferSource();
            src.buffer = clap;
            src.playbackRate.value = 0.8 + Math.random() * 0.5;
            src.connect(filter);
            src.start(now + at);
        }
    }
}

$('#ldStart').addEventListener('click', (e) => {
    unlockSound();
    document.documentElement.requestFullscreen?.().catch(() => {});
    e.currentTarget.remove();
});

// ── State ─────────────────────────────────────────────────────────────────────
async function loadNames() {
    try {
        const res = await fetch(C.urls.names, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (res.ok) {
            names = await res.json();
            redrawRows();
        }
    } catch {
        // keep the names we have; the next count change retries
    }
}

let lastEntries = null;

function renderChrome(s) {
    const shownWinner = s.phase === 'winner' && s.winner;
    const prize = shownWinner ? s.winner.prize : s.prize;
    const prizeNo = shownWinner ? s.prize_number - 1 : s.prize_number;

    const count = document.createElement('b');
    count.textContent = s.entries;
    $('#ldEntries').replaceChildren(count, t('entries'));
    $('#ldEntries').hidden = !s.show_entries;

    $('#ldPrizeOf').textContent = prize ? t('prize_of', { n: prizeNo, total: s.prize_total }) : '';
    $('#ldPrize').textContent = prize ?? t('done');
    $('#ldStubNo').textContent = prize ? ticketNo(prizeNo) : '';

    if (s.phase !== 'removed' && s.phase !== 'rolling') {
        $('#ldStatus').textContent = s.entries === 0 && prize ? t('waiting') : '';
    }

    const strip = s.winners.filter((w) => !(landing && w.name === landing.name && w.prize === landing.prize)).slice(-5);
    $('#ldStrip').replaceChildren(...strip.map((w) => {
        const el = document.createElement('div');
        el.innerHTML = '<small></small><b></b>';
        el.querySelector('small').textContent = w.prize;
        el.querySelector('b').textContent = w.name;
        return el;
    }));

    if (s.entries !== lastEntries && !landing && s.phase !== 'rolling') {
        lastEntries = s.entries;
        loadNames();
    }
}

async function apply(s, isFirst) {
    const changed = s.seq !== seq;
    seq = s.seq;

    if (changed && s.phase === 'winner' && s.winner && !isFirst) landing = s.winner;
    renderChrome(s);
    if (!changed) return;

    switch (s.phase) {
        case 'rolling':
            hideOverlays();
            $('#ldStatus').textContent = t('drawing');
            setSpeed(FAST_SPEED, 1.4);
            break;
        case 'winner':
            if (!s.winner) break;
            hideOverlays();
            if (isFirst) {
                reveal(s.winner, s.prize_number - 1, false);
                break;
            }
            $('#ldStatus').textContent = '';
            await land(s.winner);
            landing = null;
            if (seq === s.seq) reveal(s.winner, s.prize_number - 1, true);
            break;
        case 'removed':
            if (s.winner) removed(s.winner, s.prize_number, !isFirst);
            break;
        case 'board':
            showBoard(s.winners, !isFirst);
            break;
        case 'shuffle':
            hideOverlays();
            setSpeed(IDLE_SPEED);
            if (!isFirst) shuffleFx();
            break;
        default:
            hideOverlays();
            setSpeed(IDLE_SPEED);
    }
}

async function poll() {
    try {
        const res = await fetch(C.urls.state, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (res.ok) {
            await apply(await res.json(), first);
            first = false;
        }
    } catch {
        // network blip at the venue: try again next tick
    }
    setTimeout(poll, 1000);
}

poll();
