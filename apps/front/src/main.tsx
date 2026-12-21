import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import { HeroUIProvider, ToastProvider } from '@heroui/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { queryClient } from '@/lib/queryClient'
import { AuthProvider } from '@/auth'
import { installErrorReporter } from '@/lib/errorReporter'
import App from './App.tsx'
import './index.css'

installErrorReporter()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <HeroUIProvider>
      {/* 操作回饋(內建 aria-live,螢幕閱讀器讀得到) */}
      <ToastProvider placement="bottom-right" toastProps={{ variant: 'flat' }} />
      <QueryClientProvider client={queryClient}>
        <BrowserRouter>
          <AuthProvider>
            <App />
          </AuthProvider>
        </BrowserRouter>
      </QueryClientProvider>
    </HeroUIProvider>
  </StrictMode>,
)
