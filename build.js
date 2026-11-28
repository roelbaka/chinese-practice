/*
 * 连词成句 · Build the sentence: a lesson mode where the words of a sentence are shuffled and you
 * tap them into the right order. Loaded by the lesson pages; they call Build.render(app, sections).
 *
 * Sentences are cut into words with the pinyin, which writes each word as one token
 * ("Wǒ zuótiān wǎnshang shí'èr diǎn cái huí jiā."): count the syllables of each pinyin token and
 * give it that many characters. A sentence whose syllables don't line up with its characters
 * (digits, Latin letters, odd spellings) is simply left out.
 */
(function () {
  // ---------- pinyin syllables ----------
  const FINALS = "iang|iong|uang|ueng|ang|eng|ing|ong|ian|iao|uai|uan|üan|van|ai|ei|ao|ou|an|en|in|un|ün|vn|ia|ie|iu|ua|uo|ui|üe|ve|ue|er|a|o|e|i|u|ü|v";
  const SYLLABLE = new RegExp(`(zh|ch|sh|[bpmfdtnlgkhjqxrzcsyw])?(${FINALS})(?![aeiouüv])`, "g");

  /** "Nǐ hǎo" → "ni hao": strip tone marks (keeping ü) and lower-case. */
  function plain(s) {
    return s.normalize("NFD").replace(/ü/g, "ü").replace(/[̀-ͯ]/g, "").normalize("NFC").toLowerCase();
  }
  /** Number of syllables in one pinyin token, plus whether it ends in an erhua r (点儿 diǎnr). */
  function syllables(token) {
    let t = plain(token).replace(/[^a-zü']/g, "");
    let erhua = false;
    if (/[^e]r$/.test(t) && !/(er)$/.test(t)) { erhua = true; t = t.slice(0, -1); }
    let n = 0;
    for (const part of t.split("'").filter(Boolean)) n += (part.match(SYLLABLE) || []).length;
    return { n, erhua };
  }

  const HAN = /[㐀-鿿]/;
  const SPEAKER = /^([^：:。！？，\s]{1,8})[：:]\s*/;
  const SPEAKER_LATIN = /^([A-Za-zÀ-ɏ'. ]{1,24}?):\s/;

  /**
   * Cut a sentence into words: [{zh, py}], without punctuation (a full stop would give away the
   * last word; the answer shows the whole sentence again).
   * Returns null when the characters and the pinyin don't line up.
   */
  function segment(item) {
    let zh = String(item.zh || "").replace(SPEAKER, "").trim();
    let py = String(item.py || "").replace(SPEAKER_LATIN, "").trim();
    if (!zh || !py || /[A-Za-z0-9０-９]/.test(zh)) return null;
    const chars = [...zh];
    const tokens = py.split(/[\s—–-]+/).filter(t => /[a-zA-ZüÀ-ɏ]/.test(t));
    const words = [];
    let i = 0;
    const skipPunct = () => { while (i < chars.length && !HAN.test(chars[i])) i++; };
    skipPunct();
    for (const tok of tokens) {
      const { n, erhua } = syllables(tok);
      if (!n) return null;
      let w = "";
      for (let k = 0; k < n; k++) {
        if (i >= chars.length || !HAN.test(chars[i])) return null;
        w += chars[i++];
      }
      if (erhua) { if (chars[i] !== "儿") return null; w += chars[i++]; }
      words.push({ zh: w, py: tok.replace(/[.,!?;:"“”‘’()（）。，！？]+$/g, "").replace(/^[“‘"(（]+/, "") });
      skipPunct();
    }
    if (i < chars.length) return null; // characters left over
    // The capital of the first word would give away which word goes first.
    if (words.length) words[0].py = words[0].py.charAt(0).toLowerCase() + words[0].py.slice(1);
    return words;
  }

  /** The sentences of the visible sections that make a good puzzle (3–12 words). */
  function puzzles(sections) {
    const out = [];
    const seen = new Set();
    sections.forEach(sec => {
      if (sec.browseOnly) return;
      if (typeof Topics !== "undefined" && Topics.categoryOf(sec) === "words") return;
      sec.items.forEach(item => {
        const words = segment(item);
        if (!words || words.length < 3 || words.length > 12) return;
        const key = words.map(w => w.zh).join("");
        if (seen.has(key)) return;
        seen.add(key);
        out.push({ item, words, en: String(item.en || "").replace(SPEAKER_LATIN, ""),
          full: String(item.zh || "").replace(SPEAKER, "").trim(), fullPy: String(item.py || "").replace(SPEAKER_LATIN, "").trim() });
      });
    });
    return out;
  }

  // ---------- the mode ----------
  const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  function shuffle(a) { a = [...a]; for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; }

  const css = `
    .bld { max-width: 680px; margin: 0 auto; }
    .bld-en { text-align: center; color: var(--english, #80d0ff); font-size: 1.15rem; margin: .4rem 0 1rem; line-height: 1.45; }
    .bld-line { min-height: 4.2rem; display: flex; flex-wrap: wrap; gap: .45rem; align-content: flex-start; padding: .7rem; border-radius: 14px;
      border: 2px dashed var(--border, #2a2a4a); margin-bottom: 1rem; }
    .bld-line.ok { border-style: solid; border-color: var(--success, #4caf50); }
    .bld-line.bad { border-style: solid; border-color: #f44336; }
    .bld-pool { display: flex; flex-wrap: wrap; gap: .5rem; justify-content: center; min-height: 3.4rem; }
    .bld-w { font: inherit; display: inline-flex; flex-direction: column; align-items: center; padding: .45rem .75rem; border-radius: 10px; cursor: pointer;
      background: var(--card, #1a1a2e); color: var(--text, #eee); border: 1px solid var(--border, #2a2a4a); transition: transform .1s; }
    .bld-w:hover { border-color: var(--accent, #e94560); }
    .bld-w:active { transform: scale(.96); }
    .bld-w .z { font-size: 1.45rem; line-height: 1.3; }
    .bld-w .p { font-size: .72rem; color: var(--pinyin, #f0c040); }
    .bld-w.used { visibility: hidden; }
    .bld-line .bld-w { background: var(--card-hover, #222244); }
    .bld.nopy .bld-w .p { display: none; }
    .bld-ans { text-align: center; padding: 1rem; border-radius: 14px; border: 1px solid var(--border, #2a2a4a); margin-top: .5rem; }
    .bld-ans.ok { border-color: var(--success, #4caf50); } .bld-ans.bad { border-color: #f44336; }
    .bld-ans .v { font-weight: 700; margin-bottom: .4rem; }
    .bld-ans.ok .v { color: var(--success, #4caf50); } .bld-ans.bad .v { color: #f44336; }
    .bld-ans .z { font-size: 1.6rem; } .bld-ans .p { color: var(--pinyin, #f0c040); } .bld-ans .e { color: var(--english, #80d0ff); }
    .bld-bar { display: flex; justify-content: center; gap: .5rem; flex-wrap: wrap; margin-top: 1rem; }
    .bld-bar button { font: inherit; padding: .5rem 1rem; border-radius: 10px; cursor: pointer; background: transparent; color: var(--text, #eee); border: 1px solid var(--border, #2a2a4a); }
    .bld-bar button:hover { border-color: var(--accent, #e94560); }
    .bld-bar button.primary { background: var(--accent, #e94560); border-color: var(--accent, #e94560); color: #fff; }
    .bld-empty { text-align: center; color: var(--text-muted, #999); padding: 2rem; }
  `;
  let styled = false;

  let state = null; // {list, index, score, placed: [poolIndex], done, showPy}

  function render(app, sections, { rerender }) {
    if (!styled) { document.head.insertAdjacentHTML("beforeend", `<style>${css}</style>`); styled = true; }
    if (!state || state.sectionsKey !== sections.map(s => s.topic).join("|")) {
      state = { sectionsKey: sections.map(s => s.topic).join("|"), list: shuffle(puzzles(sections)), index: 0, score: 0, answered: 0,
        showPy: state ? state.showPy : true };
      state.list.forEach(p => { p.pool = shuffle(p.words.map((w, i) => ({ ...w, i }))); });
      // never start in the right order
      state.list.forEach(p => { if (p.pool.every((w, k) => w.i === k)) p.pool.reverse(); });
      state.placed = [];
      state.done = false;
    }
    if (!state.list.length) {
      app.innerHTML = `<div class="bld-empty">No sentences to build here. Try “All”, “Texts” or “Grammar”.</div>`;
      return;
    }
    const p = state.list[state.index];
    const placedSet = new Set(state.placed);
    const built = state.placed.map(k => p.pool[k]);
    const right = state.done && built.map(w => w.zh).join("") === p.words.map(w => w.zh).join("");
    const word = (w, k, where) => `<button type="button" class="bld-w ${where === "pool" && placedSet.has(k) ? "used" : ""}" data-${where}="${k}"><span class="z">${esc(w.zh)}</span><span class="p">${esc(w.py)}</span></button>`;

    app.innerHTML = `<div class="bld ${state.showPy ? "" : "nopy"}">
      <div class="quiz-score" style="text-align:center;margin:0 0 .6rem">${typeof scoreHtml === "function" ? scoreHtml(state.score, state.answered, state.list.length) : ""}</div>
      <div class="bld-en">${esc(p.en)}</div>
      <div class="bld-line ${state.done ? (right ? "ok" : "bad") : ""}">${built.map((w, n) => word(w, n, "line")).join("")}</div>
      ${state.done ? `<div class="bld-ans ${right ? "ok" : "bad"}"><div class="v">${right ? "✓ Right" : "✗ Not quite — the right order:"}</div>
          <div class="z">${esc(p.full)}</div><div class="p">${esc(p.fullPy)}</div><div class="e">${esc(p.en)}</div></div>`
        : `<div class="bld-pool">${p.pool.map((w, k) => word(w, k, "pool")).join("")}</div>`}
      <div class="bld-bar">
        ${state.done ? `<button type="button" class="primary" data-act="next">${state.index + 1 < state.list.length ? "Next →" : "Start again"}</button>`
          : `<button type="button" data-act="clear">Clear</button><button type="button" data-act="hint">Hint</button><button type="button" data-act="show">Show answer</button>`}
        <button type="button" data-act="py">${state.showPy ? "Hide pinyin" : "Show pinyin"}</button>
        <button type="button" data-act="say">&#9654; Listen</button>
      </div></div>`;

    const finish = () => {
      state.done = true;
      state.answered++;
      const ok = state.placed.map(k => p.pool[k].zh).join("") === p.words.map(w => w.zh).join("");
      if (ok) state.score++;
      try { if (window.Progress) Progress.record(p.item, ok, "连词成句 · Build"); } catch (e) {}
      if (ok && typeof speak === "function") speak(p.words.map(w => w.zh).join(""));
      rerender();
    };
    app.querySelectorAll("[data-pool]").forEach(b => b.onclick = () => {
      state.placed.push(Number(b.dataset.pool));
      if (state.placed.length === p.pool.length) finish(); else rerender();
    });
    app.querySelectorAll("[data-line]").forEach(b => b.onclick = () => {
      if (state.done) return;
      state.placed.splice(Number(b.dataset.line), 1);
      rerender();
    });
    app.querySelectorAll("[data-act]").forEach(b => b.onclick = () => {
      const act = b.dataset.act;
      if (act === "clear") { state.placed = []; }
      if (act === "py") { state.showPy = !state.showPy; }
      if (act === "say" && typeof speak === "function") speak(p.words.map(w => w.zh).join(""));
      if (act === "hint") {
        // keep the right start, then add the next right word
        let n = 0;
        while (n < state.placed.length && p.pool[state.placed[n]].i === n) n++;
        state.placed = state.placed.slice(0, n);
        const next = p.pool.findIndex((w, k) => w.i === n && !state.placed.includes(k));
        if (next >= 0) state.placed.push(next);
        if (state.placed.length === p.pool.length) { finish(); return; }
      }
      if (act === "show") { state.placed = []; finish(); return; }
      if (act === "next") {
        state.index++;
        if (state.index >= state.list.length) { state = null; }
        else { state.placed = []; state.done = false; }
      }
      rerender();
    });
  }

  window.Build = { render, segment, puzzles, reset: () => { state = null; } };
})();
