#!/usr/bin/env python3
"""組裝作品集:
1) _template.html + themes/*.css -> crm-<slug>.html(單檔可獨立分享)
2) showcase 頁兩版:
   - index.html(引用外部檔,配 http.server / 部署用)
   - crm-portfolio-all.html(六個 demo 全內嵌,單一檔案可寄人)
"""
import json
from pathlib import Path

ROOT = Path(__file__).parent

# (slug, 標題, 側欄標籤, Google Fonts 額外匯入, 一句定位, 說明, tags,
#  accent 色, 五維評分[專業/個性/科技/親和/易讀] 0-5)
THEMES = [
    ("tokyo-night", "Tokyo Night 開發者主控台", "tokyo-night", "",
     "深色 IDE 調性,對上「賣 API」的產品身分。",
     "原版設計。Tokyo Night 色票、尖銳青 + 紫對比;API key、ID、金額全等寬字體。個性放外殼,資料區冷靜清晰。",
     ["dark", "Space Grotesk", "JetBrains Mono", "原版"],
     "#2ac3de", [4, 4, 5, 2, 4]),
    ("azure-saas", "Azure SaaS 企業藍", "azure-saas",
     "@import url('https://fonts.googleapis.com/css2?family=Sora:wght@500;600;700&family=Manrope:wght@400;500;600;700&display=swap');",
     "最保守穩妥的一版,提案安全牌。",
     "明亮企業風:乾淨白底、品牌藍漸層、柔和陰影、大圓角。視覺語言貼近主流 SaaS,適合金融 / 企業客戶。",
     ["light", "Sora", "Manrope", "企業"],
     "#2563eb", [5, 2, 3, 4, 5]),
    ("solar-paper", "Solar Paper 暖紙編輯風", "solar-paper",
     "@import url('https://fonts.googleapis.com/css2?family=Fraunces:ital,wght@0,500;0,600;1,500;1,600&family=IBM+Plex+Mono:wght@400;500;600&display=swap');",
     "把管理後台做出出版品的溫度。",
     "米白紙感底色 + Fraunces 襯線斜體標題,燒橙 × 墨綠點綴。低飽和、高質感,適合品牌型 / 文化型客戶。",
     ["light", "Fraunces", "serif", "紙感"],
     "#b3400b", [4, 4, 2, 5, 4]),
    ("aurora-glass", "Aurora Glass 極光玻璃", "aurora-glass",
     "@import url('https://fonts.googleapis.com/css2?family=Sora:wght@500;600;700&family=Outfit:wght@400;500;600;700&display=swap');",
     "科技感拉滿的深空玻璃介面。",
     "深空底 + 青 / 紫 / 靛三色極光漸層,卡片玻璃擬態(blur + 半透明),關鍵數字用漸層文字。發表會 / 官網風格。",
     ["dark", "glassmorphism", "Sora", "漸層"],
     "#22d3ee", [3, 5, 5, 3, 3]),
    ("neo-brutal", "Neo Brutal 新粗獷主義", "neo-brutal",
     "@import url('https://fonts.googleapis.com/css2?family=Archivo+Black&display=swap');",
     "反模板的高聲量設計。",
     "粗黑框、硬偏移陰影、高飽和黃藍紅色塊、零圓角。每個元件都像蓋章一樣落在紙上,適合新創 / 設計圈。",
     ["light", "Archivo Black", "brutalism", "高對比"],
     "#ff4d2e", [2, 5, 3, 3, 4]),
    ("phosphor-terminal", "Phosphor Terminal 磷光終端機", "phosphor",
     "@import url('https://fonts.googleapis.com/css2?family=VT323&family=IBM+Plex+Mono:wght@400;500;600&display=swap');",
     "給工程師的復古 CRT 彩蛋。",
     "綠磷光、掃描線、文字微光暈、全等寬、零圓角。像在 1985 年的機房裡管 2026 年的訂閱平台。",
     ["dark", "CRT", "VT323", "retro"],
     "#33ff66", [2, 5, 4, 1, 2]),
]

DIMS = ["專業感", "個性", "科技感", "親和力", "易讀性"]

template = (ROOT / "_template.html").read_text(encoding="utf-8")

# ── 1) 個別單檔 ──
built = {}
for slug, title, label, fonts, *_ in THEMES:
    css = (ROOT / "themes" / f"{slug}.css").read_text(encoding="utf-8")
    html = (template
            .replace("{{TITLE}}", title)
            .replace("{{THEME_LABEL}}", label)
            .replace("{{THEME_FONTS}}", fonts)
            .replace("{{THEME_CSS}}", css))
    out = ROOT / f"crm-{slug}.html"
    out.write_text(html, encoding="utf-8")
    built[slug] = html
    print(f"built {out.name} ({len(html):,} bytes)")


def js_str(s: str) -> str:
    # JSON 字串再擋 </script> 提前閉合
    return json.dumps(s, ensure_ascii=False).replace("</", "<\\/")


def items_js(embed: bool) -> str:
    rows = []
    for slug, title, _label, _fonts, tagline, desc, tags, accent, scores in THEMES:
        fields = [
            f"slug: {js_str(slug)}",
            f"title: {js_str(title)}",
            f"tagline: {js_str(tagline)}",
            f"desc: {js_str(desc)}",
            f"tags: {json.dumps(tags, ensure_ascii=False)}",
            f"accent: {js_str(accent)}",
            f"scores: {json.dumps(scores)}",
        ]
        if embed:
            embedded = built[slug].replace(
                '<a class="back" href="index.html">← 作品集</a>',
                '<a class="back" href="#" onclick="parent.closeDemo(); return false">← 作品集</a>')
            fields.append(f"html: {js_str(embedded)}")
        else:
            fields.append(f"href: {js_str('crm-' + slug + '.html')}")
        rows.append("{" + ", ".join(fields) + "}")
    return ",\n".join(rows)


PAGE = r"""<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>CRM 平台 — 一套後台,六種面貌</title>
<style>
@import url('https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap');

:root {
  --bg: #0d0e15;
  --surface: #161826;
  --surface-2: #1e2133;
  --border: #2b2f47;
  --text: #d5dcf6;
  --muted: #7a82a8;
  --faint: #565f89;
  --accent: #2ac3de;
  --accent-2: #bb9af7;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body {
  background: var(--bg); color: var(--text);
  font-family: 'Plus Jakarta Sans', 'Noto Sans TC', sans-serif;
  overflow-x: hidden;
}
::selection { background: rgba(42,195,222,.3); }

/* ── 頂欄 ── */
.topnav {
  position: sticky; top: 0; z-index: 50;
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 28px;
  background: rgba(13,14,21,.75); backdrop-filter: blur(12px);
  border-bottom: 1px solid rgba(43,47,71,.6);
}
.topnav .brand { display: flex; align-items: center; gap: 10px; font: 700 15px 'Space Grotesk', sans-serif; }
.topnav .brand .mark { width: 22px; height: 22px; border-radius: 5px; background: linear-gradient(135deg, var(--accent), var(--accent-2)); }
.topnav .links { display: flex; gap: 4px; }
.topnav .links a {
  font: 600 11px 'JetBrains Mono', monospace; color: var(--muted); text-decoration: none;
  padding: 6px 10px; border-radius: 6px; transition: color .15s, background .15s;
}
.topnav .links a:hover { color: var(--text); background: var(--surface-2); }
@media (max-width: 800px) { .topnav .links { display: none; } }

/* ── Hero ── */
.hero {
  position: relative; overflow: hidden;
  padding: 110px 28px 90px; text-align: center;
}
.hero::before {
  content: ''; position: absolute; inset: 0; z-index: -2;
  background:
    radial-gradient(900px 500px at 75% -10%, rgba(42,195,222,.14), transparent 60%),
    radial-gradient(800px 500px at 20% 110%, rgba(187,154,247,.12), transparent 60%),
    radial-gradient(600px 400px at 5% -5%, rgba(122,162,247,.10), transparent 60%);
}
.hero::after {
  content: ''; position: absolute; inset: 0; z-index: -1; opacity: .5;
  background-image:
    linear-gradient(rgba(43,47,71,.5) 1px, transparent 1px),
    linear-gradient(90deg, rgba(43,47,71,.5) 1px, transparent 1px);
  background-size: 56px 56px;
  mask-image: radial-gradient(ellipse 70% 60% at 50% 40%, black 30%, transparent 75%);
}
.eyebrow {
  display: inline-block; font: 600 11px 'JetBrains Mono', monospace; letter-spacing: .22em;
  color: var(--accent); border: 1px solid rgba(42,195,222,.35); border-radius: 99px;
  padding: 6px 16px; margin-bottom: 28px;
  animation: rise .7s cubic-bezier(0.16,1,0.3,1) both;
}
h1.display {
  font: 700 clamp(38px, 7vw, 72px)/1.12 'Space Grotesk', 'Noto Sans TC', sans-serif;
  letter-spacing: -.01em;
  animation: rise .7s cubic-bezier(0.16,1,0.3,1) .08s both;
}
h1.display em {
  font-style: normal;
  background: linear-gradient(92deg, var(--accent), var(--accent-2));
  -webkit-background-clip: text; background-clip: text; color: transparent;
}
.hero .lead {
  max-width: 560px; margin: 22px auto 0; color: var(--muted); font-size: 15px; line-height: 1.8;
  animation: rise .7s cubic-bezier(0.16,1,0.3,1) .16s both;
}
.hero .cta { margin-top: 36px; display: flex; gap: 12px; justify-content: center; flex-wrap: wrap;
  animation: rise .7s cubic-bezier(0.16,1,0.3,1) .24s both; }
.btn {
  display: inline-block; text-decoration: none; cursor: pointer;
  font: 600 13px 'Plus Jakarta Sans', sans-serif;
  border-radius: 10px; padding: 11px 22px; transition: transform .15s, box-shadow .15s, background .15s;
}
.btn.primary { background: linear-gradient(92deg, var(--accent), #4aa8e8); color: #0a1117; }
.btn.primary:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(42,195,222,.35); }
.btn.ghost { color: var(--text); border: 1px solid var(--border); background: rgba(255,255,255,.02); }
.btn.ghost:hover { background: var(--surface-2); transform: translateY(-2px); }
.stats {
  margin: 64px auto 0; display: flex; justify-content: center; gap: 0; flex-wrap: wrap;
  animation: rise .7s cubic-bezier(0.16,1,0.3,1) .32s both;
}
.stat { padding: 0 36px; text-align: center; border-left: 1px solid var(--border); }
.stat:first-child { border-left: 0; }
.stat .v { font: 600 34px 'Space Grotesk', sans-serif; }
.stat .k { margin-top: 4px; font: 500 11px 'JetBrains Mono', monospace; letter-spacing: .12em; color: var(--faint); }
@keyframes rise { from { opacity: 0; transform: translateY(24px); } }

/* ── 跑馬燈 ── */
.marquee {
  border-block: 1px solid var(--border); padding: 14px 0; overflow: hidden;
  background: rgba(22,24,38,.5);
}
.marquee .track {
  display: flex; gap: 48px; width: max-content;
  animation: scroll 30s linear infinite;
  font: 500 12px 'JetBrains Mono', monospace; letter-spacing: .18em; color: var(--faint);
  text-transform: uppercase; white-space: nowrap;
}
.marquee .track span::before { content: '◆'; margin-right: 48px; color: var(--accent); opacity: .5; }
@keyframes scroll { to { transform: translateX(-50%); } }

/* ── Showcase rows ── */
.showcase { max-width: 1200px; margin: 0 auto; padding: 90px 28px 40px; }
.sec-head { text-align: center; margin-bottom: 80px; }
.sec-head h2 { font: 700 clamp(26px, 4vw, 40px) 'Space Grotesk', 'Noto Sans TC', sans-serif; }
.sec-head p { margin-top: 10px; color: var(--muted); font-size: 14px; }

.row {
  display: grid; grid-template-columns: minmax(0, 7fr) minmax(0, 5fr); gap: 56px;
  align-items: center; padding: 56px 0;
  opacity: 0; transform: translateY(36px);
  transition: opacity .7s cubic-bezier(0.16,1,0.3,1), transform .7s cubic-bezier(0.16,1,0.3,1);
}
.row.vis { opacity: 1; transform: none; }
.row:nth-child(even) .preview { order: 2; }
.row + .row { border-top: 1px dashed var(--border); }
@media (max-width: 900px) {
  .row { grid-template-columns: 1fr; gap: 28px; }
  .row:nth-child(even) .preview { order: 0; }
}

/* 瀏覽器外框 */
.browser {
  border: 1px solid var(--border); border-radius: 14px; overflow: hidden;
  background: var(--surface);
  box-shadow: 0 24px 64px rgba(0,0,0,.45), 0 0 0 1px color-mix(in srgb, var(--row-accent) 18%, transparent);
  transition: transform .3s cubic-bezier(0.16,1,0.3,1), box-shadow .3s;
}
.browser:hover { transform: translateY(-6px); box-shadow: 0 32px 80px rgba(0,0,0,.55), 0 0 0 1px color-mix(in srgb, var(--row-accent) 45%, transparent), 0 0 40px color-mix(in srgb, var(--row-accent) 18%, transparent); }
.browser .chrome {
  display: flex; align-items: center; gap: 10px;
  padding: 10px 14px; background: var(--surface-2); border-bottom: 1px solid var(--border);
}
.browser .dots { display: flex; gap: 6px; }
.browser .dots i { width: 10px; height: 10px; border-radius: 50%; }
.browser .dots i:nth-child(1) { background: #f7768e; }
.browser .dots i:nth-child(2) { background: #e0af68; }
.browser .dots i:nth-child(3) { background: #9ece6a; }
.browser .url {
  flex: 1; text-align: center; font: 500 11px 'JetBrains Mono', monospace; color: var(--faint);
  background: var(--bg); border: 1px solid var(--border); border-radius: 6px; padding: 4px 12px;
  max-width: 320px; margin: 0 auto; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.viewport { position: relative; overflow: hidden; background: #0c0d14; cursor: pointer; }
.viewport iframe { width: 1440px; height: 900px; border: 0; transform-origin: 0 0; pointer-events: none; display: block; }
.viewport .hint {
  position: absolute; inset: 0; display: grid; place-items: center;
  background: rgba(10,11,18,.45); opacity: 0; transition: opacity .25s;
}
.viewport:hover .hint { opacity: 1; }
.viewport .hint span {
  font: 600 12px 'Plus Jakarta Sans', sans-serif; color: #fff;
  background: color-mix(in srgb, var(--row-accent) 80%, #000);
  border-radius: 99px; padding: 10px 22px; box-shadow: 0 8px 24px rgba(0,0,0,.4);
}

/* 文案側 */
.info .num {
  font: 700 13px 'JetBrains Mono', monospace; letter-spacing: .2em; color: var(--row-accent);
}
.info h3 { margin-top: 10px; font: 700 clamp(22px, 3vw, 30px) 'Space Grotesk', 'Noto Sans TC', sans-serif; }
.info .tagline { margin-top: 8px; font-size: 14px; color: var(--text); font-weight: 600; }
.info .desc { margin-top: 10px; color: var(--muted); font-size: 13.5px; line-height: 1.85; }
.info .tags { margin-top: 16px; display: flex; flex-wrap: wrap; gap: 6px; }
.tag {
  font: 500 10px 'JetBrains Mono', monospace; letter-spacing: .05em;
  color: var(--muted); background: var(--surface-2); border: 1px solid var(--border);
  border-radius: 99px; padding: 3px 10px;
}
.meters { margin-top: 22px; display: grid; gap: 8px; }
.meter { display: grid; grid-template-columns: 52px 1fr 26px; align-items: center; gap: 10px; }
.meter .k { font: 500 11px 'Plus Jakarta Sans', sans-serif; color: var(--faint); }
.meter .track { height: 4px; border-radius: 99px; background: var(--surface-2); overflow: hidden; }
.meter .fill {
  height: 100%; width: 0; border-radius: 99px;
  background: linear-gradient(90deg, color-mix(in srgb, var(--row-accent) 55%, transparent), var(--row-accent));
  transition: width .9s cubic-bezier(0.16,1,0.3,1);
}
.row.vis .fill { width: var(--w); }
.meter .v { font: 500 10px 'JetBrains Mono', monospace; color: var(--faint); text-align: right; }
.info .act { margin-top: 26px; }
.info .act .btn.primary {
  background: var(--row-accent); color: #0a0c12;
}
.info .act .btn.primary:hover { box-shadow: 0 8px 24px color-mix(in srgb, var(--row-accent) 40%, transparent); }

/* ── footer ── */
footer {
  margin-top: 80px; border-top: 1px solid var(--border);
  padding: 40px 28px 56px; text-align: center;
}
footer .f1 { font: 600 14px 'Space Grotesk', sans-serif; }
footer .f2 { margin-top: 8px; font: 400 11px 'JetBrains Mono', monospace; color: var(--faint); line-height: 1.9; }

/* ── 全螢幕 demo overlay ── */
#overlay { display: none; position: fixed; inset: 0; z-index: 100; background: var(--bg); flex-direction: column; }
#overlay.open { display: flex; }
#overlay .bar {
  display: flex; align-items: center; justify-content: space-between;
  padding: 10px 16px; background: var(--surface); border-bottom: 1px solid var(--border);
}
#overlay .bar .t { font: 600 14px 'Space Grotesk', sans-serif; }
#overlay .bar .t b { color: var(--ov-accent, var(--accent)); margin-right: 10px; font: 700 12px 'JetBrains Mono', monospace; letter-spacing: .15em; }
#overlay .bar button {
  font: 600 12px 'Plus Jakarta Sans', sans-serif; cursor: pointer;
  color: var(--text); background: var(--surface-2); border: 1px solid var(--border);
  border-radius: 8px; padding: 6px 14px;
}
#overlay .bar button:hover { border-color: var(--accent); color: var(--accent); }
#overlay iframe { flex: 1; border: 0; width: 100%; }

@media (prefers-reduced-motion: reduce) {
  * { animation: none !important; transition: none !important; }
  .row { opacity: 1; transform: none; }
  .row .fill { width: var(--w); }
}
</style>
</head>
<body>

<div class="topnav">
  <div class="brand"><div class="mark"></div>CRM 平台 · 風格作品集</div>
  <div class="links" id="navlinks"><a href="#top">TOP</a></div>
</div>

<section class="hero" id="top">
  <div class="eyebrow">CRM PLATFORM · DESIGN SHOWCASE</div>
  <h1 class="display">一套後台<br /><em>六種面貌</em></h1>
  <p class="lead">同一套訂閱平台管理後台 — 同資料、同版面、同互動 — 只換設計系統。
    每一版都是可互動的完整 demo:13 個功能頁、免登入、單一 HTML 檔。</p>
  <div class="cta">
    <a class="btn primary" href="#showcase">瀏覽六種風格 ↓</a>
    <a class="btn ghost" id="cta-original">直接看原版 Demo</a>
  </div>
  <div class="stats">
    <div class="stat"><div class="v">6</div><div class="k">DESIGN SYSTEMS</div></div>
    <div class="stat"><div class="v">13</div><div class="k">ADMIN PAGES</div></div>
    <div class="stat"><div class="v">1</div><div class="k">HTML FILE</div></div>
    <div class="stat"><div class="v">0</div><div class="k">DEPENDENCIES</div></div>
  </div>
</section>

<div class="marquee"><div class="track" id="marquee"></div></div>

<section class="showcase" id="showcase">
  <div class="sec-head">
    <h2>六種設計系統</h2>
    <p>hover 預覽即時渲染;點開全螢幕互動。評分為相對定位,幫客戶快速選方向。</p>
  </div>
  <div id="rows"></div>
</section>

<footer>
  <div class="f1">CRM 平台 — 訂閱制 API 閘道 + 客戶管理後台</div>
  <div class="f2">靜態展示 · 免登入 · 資料皆為示意<br />樣式改 themes/*.css → python3 build.py 重組 · 評分維度:__DIMS__</div>
</footer>

<div id="overlay">
  <div class="bar">
    <div class="t" id="ov-title"></div>
    <button onclick="closeDemo()">✕ 關閉(Esc)</button>
  </div>
  <iframe id="ov-frame"></iframe>
</div>

<script>
const DIMS = __DIMS_JS__;
const ITEMS = [__ITEMS__];

// 跑馬燈(兩份接續無縫)
const names = ITEMS.map(i => i.title).concat(ITEMS.map(i => i.title));
document.getElementById('marquee').innerHTML = names.map(n => `<span>${n}</span>`).join('');

// 頂欄錨點
document.getElementById('navlinks').innerHTML =
  ITEMS.map((it, i) => `<a href="#t-${it.slug}">${String(i + 1).padStart(2, '0')}</a>`).join('') +
  '<a href="#top">TOP</a>';

// Showcase rows
const rows = document.getElementById('rows');
ITEMS.forEach((it, i) => {
  const sec = document.createElement('section');
  sec.className = 'row';
  sec.id = 't-' + it.slug;
  sec.style.setProperty('--row-accent', it.accent);
  sec.innerHTML = `
    <div class="preview">
      <div class="browser">
        <div class="chrome">
          <div class="dots"><i></i><i></i><i></i></div>
          <div class="url">crm-admin · ${it.slug}</div>
        </div>
        <div class="viewport">
          <div class="hint"><span>▶ 開啟互動 Demo</span></div>
        </div>
      </div>
    </div>
    <div class="info">
      <div class="num">STYLE ${String(i + 1).padStart(2, '0')} / ${String(ITEMS.length).padStart(2, '0')}</div>
      <h3>${it.title}</h3>
      <div class="tagline">${it.tagline}</div>
      <p class="desc">${it.desc}</p>
      <div class="tags">${it.tags.map(t => `<span class="tag">${t}</span>`).join('')}</div>
      <div class="meters">${it.scores.map((s, d) => `
        <div class="meter">
          <span class="k">${DIMS[d]}</span>
          <span class="track"><span class="fill" style="--w:${s * 20}%"></span></span>
          <span class="v">${s}.0</span>
        </div>`).join('')}
      </div>
      <div class="act"><a class="btn primary demo-btn">開啟完整 Demo →</a></div>
    </div>`;

  const vp = sec.querySelector('.viewport');
  const frame = document.createElement('iframe');
  frame.setAttribute('tabindex', '-1');
  frame.setAttribute('scrolling', 'no');
  frame.loading = 'lazy';
  if (it.html) frame.srcdoc = it.html; else frame.src = it.href;
  vp.prepend(frame);

  vp.onclick = () => openDemo(it);
  sec.querySelector('.demo-btn').onclick = () => openDemo(it);
  rows.appendChild(sec);
});

// 預覽縮放:iframe 1440x900 依容器寬等比縮
function fit() {
  document.querySelectorAll('.viewport').forEach(vp => {
    const w = vp.clientWidth;
    const s = w / 1440;
    vp.style.height = Math.round(900 * s) + 'px';
    vp.querySelector('iframe').style.transform = `scale(${s})`;
  });
}
addEventListener('resize', fit);
fit();

// 滾動進場
const io = new IntersectionObserver(es => es.forEach(e => {
  if (e.isIntersecting) { e.target.classList.add('vis'); io.unobserve(e.target); }
}), { threshold: 0.15 });
document.querySelectorAll('.row').forEach(r => io.observe(r));

// 全螢幕 demo
const overlay = document.getElementById('overlay');
const ovFrame = document.getElementById('ov-frame');
function openDemo(it) {
  if (!it.html) { location.href = it.href; return; }
  document.getElementById('ov-title').innerHTML =
    `<b>STYLE ${String(ITEMS.indexOf(it) + 1).padStart(2, '0')}</b>${it.title}`;
  overlay.style.setProperty('--ov-accent', it.accent);
  ovFrame.srcdoc = it.html;
  overlay.classList.add('open');
  document.body.style.overflow = 'hidden';
}
function closeDemo() {
  overlay.classList.remove('open');
  ovFrame.srcdoc = '';
  document.body.style.overflow = '';
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeDemo(); });
document.getElementById('cta-original').onclick = () => openDemo(ITEMS[0]);
</script>
</body>
</html>
"""

page = PAGE.replace("__DIMS__", " / ".join(DIMS)).replace("__DIMS_JS__", json.dumps(DIMS, ensure_ascii=False))

for name, embed in [("index.html", False), ("crm-portfolio-all.html", True)]:
    html = page.replace("__ITEMS__", items_js(embed))
    (ROOT / name).write_text(html, encoding="utf-8")
    print(f"built {name} ({len(html):,} bytes)")
