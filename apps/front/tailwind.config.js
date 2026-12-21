import { heroui } from '@heroui/react'

// 主題一律引用 src/styles/tokens.css 的 CSS 變數(Tokyo Night 系)。
// Tailwind utility 走 var();HeroUI 元件主題用對應 hex 覆寫(它的 color-mix 需實值)。
/** @type {import('tailwindcss').Config} */
export default {
  content: [
    './index.html',
    './src/**/*.{ts,tsx}',
    './node_modules/**/@heroui/theme/dist/**/*.{js,ts,jsx,tsx}',
  ],
  darkMode: 'class',
  theme: {
    extend: {
      fontFamily: {
        display: ['var(--font-display)'],
        sans: ['var(--font-ui)'],
        mono: ['var(--font-mono)'],
      },
      colors: {
        bg: 'var(--bg)',
        'bg-elevated': 'var(--bg-elevated)',
        surface: 'var(--surface)',
        'surface-2': 'var(--surface-2)',
        border: 'var(--border)',
        'border-soft': 'var(--border-soft)',
        content: 'var(--text)',
        'content-muted': 'var(--text-muted)',
        'content-faint': 'var(--text-faint)',
        accent: 'var(--accent)',
        'accent-2': 'var(--accent-2)',
        success: 'var(--success)',
        warning: 'var(--warning)',
        danger: 'var(--danger)',
        info: 'var(--info)',
      },
      borderRadius: {
        sm: 'var(--radius-sm)',
        DEFAULT: 'var(--radius)',
        lg: 'var(--radius-lg)',
      },
      boxShadow: {
        glow: 'var(--glow)',
        card: 'var(--shadow)',
      },
    },
  },
  plugins: [
    heroui({
      themes: {
        dark: {
          colors: {
            background: '#1a1b26',
            foreground: '#c0caf5',
            content1: '#24283b',
            content2: '#2f344d',
            content3: '#2a2e42',
            divider: '#3b4261',
            focus: '#2ac3de',
            default: { DEFAULT: '#2f344d', foreground: '#c0caf5' },
            primary: { DEFAULT: '#2ac3de', foreground: '#11131c' },
            secondary: { DEFAULT: '#bb9af7', foreground: '#11131c' },
            success: { DEFAULT: '#9ece6a', foreground: '#11131c' },
            warning: { DEFAULT: '#e0af68', foreground: '#11131c' },
            danger: { DEFAULT: '#f7768e', foreground: '#11131c' },
          },
        },
      },
    }),
  ],
}
