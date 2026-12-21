# front — 前端慣例(Claude Code 讀)

> 做這個 app 的任何 UI 前,先讀本檔。技術棧見根 `CLAUDE.md` §4。
> 設計 token 在 `src/styles/tokens.css`,**所有顏色/字體/動畫時長都用那裡的 CSS 變數**,不要寫死。

---

## 1. 美學提示詞(整體調性)

<frontend_aesthetics>
避免生成平庸、大眾化的網頁設計（AI slop）。請創造具有創意、獨特性且令人驚喜的前端介面。重點如下：
Typography (字體): 選擇美觀且獨特的字體。絕對不要使用 Arial 或 Inter 等通用字體；優先選擇能提升視覺檔次的字體（Google Fonts 字族可用，但一律以 `@fontsource-variable/*` 自架——正式環境 CSP 是 `default-src 'self'`，外部字體載入會被擋）。
Color & Theme (色彩與主題): 致力於一致的審美風格。使用 CSS 變數確保一致性。大膽使用主導色與尖銳的對比色，而非平淡均勻的配色。可以從 IDE 主題（如 Dracula, Tokyo Night）或文化美學中汲取靈感。
Motion (動態): 用 GSAP（見 §4）實現微互動。優先考慮「一氣呵成」的頁面加載動畫（timeline + stagger 錯落開啟），這比零散的互動更能提升質感。
Backgrounds (背景): 創造大氣與深度感。不要只用素色，嘗試堆疊 CSS 漸層、幾何圖形或符合整體審美的背景特效。
嚴格避免：過度使用的字體族 (Inter, Roboto, Arial, 系統默認)；老掉牙的配色（如白底配紫色漸層）；可預測的佈局與組件模式；缺乏情境個性的模板化設計。
請發揮創意，做出出人意料且真正符合情境的設計選擇。
</frontend_aesthetics>

## 2. 後台校準規則(重要 — 這是資料密集的管理工具,不是驚豔型網站)

上面的美學要套用,但**依介面類型分層**,別讓裝飾傷到可用性:

- **個性放外殼**:側欄、頂欄、登入頁、空狀態、儀表板卡片 —— 盡情用字體、漸層、開場動畫。
- **資料區保持冷靜清晰**:表格、表單、詳情頁 —— **高對比、低裝飾、動畫克制**(短,且**不要每個操作都動**;熟手最怕等)。
- **採「開發者主控台」美學**:深色 IDE 調性(Tokyo Night 系),既獨特又對上「賣 API」的產品身分。
  API key / ID / 數字一律用**等寬字體**(`--font-mono`)。
- **公開面才火力全開**:未來的 landing / 文件站 / 訂閱戶自助前端可放大美學;管理後台以效率為先。
- 一律尊重 `prefers-reduced-motion`(tokens.css 已含關閉動畫的 fallback)。

## 3. HeroUI 用法

元件庫天生會把畫面拉向「模板感」。解法:把 HeroUI 當**無障礙原語**,**用 tokens.css 的變數大幅覆寫它的 theme**
(顏色、圓角、字體),再自己疊上字體 / 背景 / 動態的個性。**不要用 HeroUI 預設長相直接交付。**

## 4. 動態:GSAP

- 已選 **GSAP**(現 100% 免費,含所有 plugin)。React 用 `useGSAP()`(`@gsap/react`),自動處理 scope 與 cleanup。
- **主力用在「進場」**:主要視圖載入時用 timeline + `stagger` 做「一氣呵成」的錯落開場
  (儀表板卡片、列表首屏、登入頁)。動畫時長用 `--motion-*`、緩動用 `--ease-*`。
- 高頻操作(表格排序、篩選、開關)**不加動畫或只用極短過場**。
- ScrollTrigger 等留給公開面;後台少用。
- GSAP 正確寫法由官方 skill 提供(已在團隊的 Claude Code 安裝:
  `npx skills add https://github.com/greensock/gsap-skills`)。

```tsx
// 進場 stagger 範例
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
const ref = useRef<HTMLDivElement>(null);
useGSAP(() => {
  gsap.from(".card", {
    y: 16, autoAlpha: 0, duration: 0.4, ease: "power3.out",
    stagger: 0.06,
  });
}, { scope: ref });
```

## 5. 資料層與 API 慣例

- **server state 用 TanStack Query**(快取、重抓、mutation);不要自己用 useEffect+useState 拉資料。
- **資料表用 TanStack Table**(CRM 大量表格);搭 HeroUI 的 Table 樣式。
- **表單用 React Hook Form + Zod**(schema 驗證)。
- **認證**:session cookie(HttpOnly)+ CSRF。登入打 `/admin/login`,之後每個請求自動帶 cookie;
  axios 設 `withCredentials` + `withXSRFToken`,寫入前會先取 `/admin/csrf-cookie`。
  **憑證不進 localStorage**——那裡的東西一個 XSS 就能整包偷走。
- **API 一律用同網域相對路徑**(`/admin`、`/storage`),由 vite dev server(`vite.config.ts` 的 proxy)
  或正式環境的 nginx 轉給 dbap。**不要再用 `VITE_DBAP_URL` 這類絕對網址**:跨網域 cookie 在
  現代瀏覽器上等於沒有,而且 dbap 刻意不上外網。
- Vite 在 Docker 裡 HMR 要在 `vite.config` 設 `server: { host: true, port: 5173 }`。

## 6. 頁面範圍

現有頁面見根 `CLAUDE.md` §9(元件);需求範圍見 `docs/REQUIREMENTS.md`。
