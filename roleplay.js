/*
 * 🎭 Role play: act out a dialogue. Pick a speaker; the page plays the other part (shown, and read
 * aloud only when you tap ▶) and when it's your turn you pick your line from three. Started from the "Role play" button
 * on a conversation in Browse (lesson pages): RolePlay.start(container, section, { onClose }).
 */
(function () {
  const SPEAKER = /^([^：:。！？，\s]{1,8})：\s*/;
  const SPEAKER_LATIN = /^([A-Za-zÀ-ɏ'. ]{1,24}?):\s/;
  const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  const shuffle = a => { a = [...a]; for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; };
  const say = text => { if (typeof speak === "function") speak(text); };

  /** The lines of a dialogue that have a speaker: {who, whoEn, zh, py, en, item}. */
  function linesOf(section) {
    return section.items.map(item => {
      const m = String(item.zh || "").match(SPEAKER);
      if (!m) return null;
      const pm = String(item.py || "").match(SPEAKER_LATIN);
      const em = String(item.en || "").match(SPEAKER_LATIN);
      return {
        who: m[1], whoEn: em ? em[1] : "", item,
        zh: item.zh.slice(m[0].length).trim(),
        py: pm ? item.py.slice(pm[0].length).trim() : item.py,
        en: em ? item.en.slice(em[0].length).trim() : item.en,
      };
    }).filter(Boolean);
  }

  /** Every dialogue line of the lesson, for wrong options (other lines of the same speaker first). */
  function lessonLines() {
    const sections = typeof DATA !== "undefined" ? DATA : [];
    return sections.flatMap(s => s.browseOnly ? [] : linesOf(s));
  }

  const css = `
    .rp-head { display: flex; justify-content: space-between; align-items: center; gap: .6rem; flex-wrap: wrap; padding: .5rem 1rem .2rem; }
    .rp-head b { font-size: 1rem; }
    .rp-head button, .rp-pick button, .rp-end button { font: inherit; font-size: .85rem; padding: .35rem .8rem; border-radius: 999px; cursor: pointer;
      background: transparent; color: var(--text, #eee); border: 1px solid var(--border, #2a2a4a); }
    .rp-head button:hover, .rp-pick button:hover, .rp-end button:hover { border-color: var(--accent, #e94560); }
    .rp-pick { text-align: center; padding: 1.2rem 1rem 1.4rem; }
    .rp-pick p { color: var(--text-muted, #999); margin-bottom: .8rem; }
    .rp-pick .roles { display: flex; justify-content: center; gap: .6rem; flex-wrap: wrap; }
    .rp-pick .roles button { font-size: 1.05rem; padding: .6rem 1.2rem; }
    .rp-pick .roles button small { color: var(--text-muted, #999); }
    .rp-choices { display: grid; gap: .5rem; padding: .6rem 1rem 1rem; }
    .rp-choices .ask { color: var(--text-muted, #999); font-size: .8rem; letter-spacing: .5px; text-transform: uppercase; text-align: right; }
    .rp-want { text-align: right; color: var(--english, #80d0ff); font-size: .9rem; margin: -.2rem 0 .2rem; }
    .rp-opt { font: inherit; text-align: left; padding: .65rem .9rem; border-radius: 14px 14px 4px 14px; cursor: pointer; margin-left: auto; max-width: 88%;
      background: var(--bg, #0f0f0f); color: var(--text, #eee); border: 1px dashed var(--accent, #e94560); }
    .rp-opt:hover { border-style: solid; }
    .rp-opt .z { display: block; font-size: 1.2rem; }
    .rp-opt .p { display: block; font-size: .8rem; color: var(--pinyin, #f0c040); }
    .rp-opt.wrong { border: 1px solid #f44336; opacity: .55; animation: rpshake .35s; }
    @keyframes rpshake { 25% { transform: translateX(-5px); } 75% { transform: translateX(5px); } }
    .rp-thinking { color: var(--text-muted, #999); font-size: .85rem; padding: .2rem 1.3rem .8rem; }
    .rp-end { text-align: center; padding: 1rem 1rem 1.3rem; }
    .rp-end .score { font-size: 1.5rem; font-weight: 700; margin-bottom: .3rem; }
    .rp-end .btns { display: flex; justify-content: center; gap: .5rem; flex-wrap: wrap; margin-top: .7rem; }
    .card.say.rp-new { animation: rpin .3s ease-out; }
    .rp-nopy .rp-opt .p, .rp-nopy .card.say .pinyin { display: none; }
    .rp-head .rp-tools { display: flex; gap: .4rem; }
    .rp-head button.on { border-color: var(--accent, #e94560); color: var(--accent, #e94560); }
    @keyframes rpin { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
  `;
  let styled = false;

  /**
   * pinyin: {get, set} for the lesson page's "Hide pinyin" setting, so the role play follows it and
   * a change made here stays when you go back to the text.
   */
  function start(box, section, { onClose, pinyin = null }) {
    if (!styled) { document.head.insertAdjacentHTML("beforeend", `<style>${css}</style>`); styled = true; }
    const lines = linesOf(section);
    const speakers = [...new Set(lines.map(l => l.who))];
    const enName = Object.fromEntries(lines.map(l => [l.who, l.whoEn]));
    let me = null, pos = 0, right = 0, wrongs = 0, timer = null;
    const app = box.closest("#app");
    let hidePy = pinyin ? !!pinyin.get() : !!app?.classList.contains("hide-py");
    const applyPy = () => {
      box.classList.toggle("rp-nopy", hidePy);
      app?.classList.toggle("hide-py", hidePy);
      const tog = document.getElementById("togPy");
      if (tog) tog.checked = hidePy;
    };
    applyPy();

    const bubble = (l, mine, fresh) => `
      <div class="who-line ${mine ? "right" : "left"}"><b>${esc(l.who)}</b>${l.whoEn ? ` · ${esc(l.whoEn)}` : ""}${mine ? " (you)" : ""}</div>
      <div class="card say ${mine ? "right" : "left"} ${fresh ? "rp-new" : ""}" data-zh="${esc(l.zh)}">
        <div class="chinese">${esc(l.zh)}</div><div class="pinyin">${esc(l.py)}</div><div class="english">${esc(l.en)}</div>
        <button type="button" class="speaker-icon" title="Listen">&#9654;</button>
      </div>`;
    const head = () => `<div class="rp-head"><b>🎭 Role play${me ? ` · you are ${esc(me)}` : ""}</b>
      <span class="rp-tools"><button type="button" data-rp="py" class="${hidePy ? "on" : ""}">${hidePy ? "Show pinyin" : "Hide pinyin"}</button>
      <button type="button" data-rp="close">✕ Close</button></span></div>`;
    const wire = () => {
      box.querySelectorAll('[data-rp="close"]').forEach(b => b.onclick = () => { clearTimeout(timer); box.classList.remove("rp-nopy"); onClose(); });
      box.querySelectorAll('[data-rp="py"]').forEach(b => b.onclick = () => {
        hidePy = !hidePy;
        if (pinyin) pinyin.set(hidePy);
        applyPy();
        b.classList.toggle("on", hidePy);
        b.textContent = hidePy ? "Show pinyin" : "Hide pinyin";
      });
      box.querySelectorAll(".card.say .speaker-icon").forEach(b => b.onclick = e => { e.stopPropagation(); say(b.closest(".card").dataset.zh); });
    };

    function pick() {
      box.innerHTML = `${head()}<div class="rp-pick"><p>Which part do you want to play?</p>
        <div class="roles">${speakers.map(s => `<button type="button" data-role="${esc(s)}">${esc(s)}${enName[s] ? ` <small>${esc(enName[s])}</small>` : ""}</button>`).join("")}</div></div>`;
      box.querySelectorAll("[data-role]").forEach(b => b.onclick = () => { me = b.dataset.role; pos = 0; right = 0; wrongs = 0; play(); });
      wire();
    }

    /** Draw the conversation so far, then either play the other part or offer your choices. */
    function play(fresh = -1) {
      clearTimeout(timer);
      const done = lines.slice(0, pos);
      let html = head() + done.map((l, i) => bubble(l, l.who === me, i === fresh)).join("");
      if (pos >= lines.length) {
        const mine = lines.filter(l => l.who === me).length;
        html += `<div class="rp-end"><div class="score">${right} / ${mine} right first time</div>
          <div class="muted">${wrongs ? `${wrongs} wrong ${wrongs === 1 ? "try" : "tries"} on the way` : "Perfect — no wrong tries!"}</div>
          <div class="btns"><button type="button" data-rp="again">Again</button>
          ${speakers.length > 1 ? `<button type="button" data-rp="switch">Switch role</button>` : ""}
          <button type="button" data-rp="close">Close</button></div></div>`;
        box.innerHTML = html;
        box.querySelector('[data-rp="again"]').onclick = () => { pos = 0; right = 0; wrongs = 0; play(); };
        const sw = box.querySelector('[data-rp="switch"]');
        if (sw) sw.onclick = () => { me = speakers[(speakers.indexOf(me) + 1) % speakers.length]; pos = 0; right = 0; wrongs = 0; play(); };
        wire();
        return;
      }
      const line = lines[pos];
      if (line.who !== me) {
        // the other part: show it (▶ on the bubble reads it out), move on after a pause that fits the line
        box.innerHTML = html + bubble(line, false, true) + `<div class="rp-thinking">…</div>`;
        wire();
        pos++;
        timer = setTimeout(() => play(), 900 + [...line.zh].length * 230);
        return;
      }
      // your turn: the right line and two others (preferably your own other lines)
      const pool = lessonLines().filter(l => l.zh !== line.zh);
      const same = shuffle(pool.filter(l => l.who === me));
      const others = shuffle(pool.filter(l => l.who !== me));
      const wrong = [];
      for (const l of [...same, ...others]) {
        if (wrong.length >= 2) break;
        if (!wrong.some(w => w.zh === l.zh)) wrong.push(l);
      }
      const options = shuffle([line, ...wrong]);
      let firstTry = true;
      box.innerHTML = html + `<div class="rp-choices"><div class="ask">Your turn — what does ${esc(me)} say?</div>
        <div class="rp-want">💬 ${esc(line.en)}</div>
        ${options.map((o, i) => `<button type="button" class="rp-opt" data-o="${i}"><span class="z">${esc(o.zh)}</span><span class="p">${esc(o.py)}</span></button>`).join("")}</div>`;
      wire();
      box.querySelectorAll(".rp-opt").forEach(b => b.onclick = () => {
        const o = options[Number(b.dataset.o)];
        if (o.zh === line.zh) {
          if (firstTry) right++;
          try { if (window.Progress) Progress.record(line.item, firstTry, "🎭 Role play"); } catch (e) {}
          pos++;
          play(pos - 1);
        } else {
          firstTry = false;
          wrongs++;
          b.classList.add("wrong");
          b.disabled = true;
        }
      });
      box.querySelector(".rp-opt")?.focus();
    }

    if (speakers.length < 2) { onClose(); return; }
    pick();
  }

  window.RolePlay = { start, linesOf };
})();
