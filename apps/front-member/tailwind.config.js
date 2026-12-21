import { heroui } from '@heroui/react'

// 主題引用 src/styles/tokens.css 的 CSS 變數(明亮會員面主題)。
// Tailwind utility 走 var();HeroUI 元件主題用對應 hex 覆寫(它的 color-mix 需實值)。
/** @type {import('tailwindcss').Config} */
export default {
  content: [
    './index.html',
    './src/**/*.{ts,tsx}',
    './node_modules/**/@heroui/theme/dist/**/*.{js,ts,jsx,tsx}',
  ],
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
        light: {
          colors: {
            background: '#f6f7fb',
            foreground: '#1f2330',
            content1: '#ffffff',
            content2: '#f1f2f8',
            content3: '#eef0f6',
            divider: '#e3e5ee',
            focus: '#6d5efc',
            default: { DEFAULT: '#f1f2f8', foreground: '#1f2330' },
            primary: { DEFAULT: '#6d5efc', foreground: '#ffffff' },
            secondary: { DEFAULT: '#18b8a6', foreground: '#ffffff' },
            success: { DEFAULT: '#1aa86b', foreground: '#ffffff' },
            warning: { DEFAULT: '#d9920a', foreground: '#ffffff' },
            danger: { DEFAULT: '#e0445e', foreground: '#ffffff' },
          },
        },
      },
    }),
  ],
}
