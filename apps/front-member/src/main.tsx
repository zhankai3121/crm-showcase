import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import { HeroUIProvider, ToastProvider } from '@heroui/react'
import { AuthProvider } from '@/auth'
import { BrandingProvider } from '@/lib/branding'
import { installErrorReporter } from '@/lib/errorReporter'
import App from './App.tsx'
import './index.css'

installErrorReporter()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <HeroUIProvider>
      <ToastProvider placement="bottom-right" toastProps={{ variant: 'flat' }} />
      <BrowserRouter>
        <BrandingProvider>
          <AuthProvider>
            <App />
          </AuthProvider>
        </BrandingProvider>
      </BrowserRouter>
    </HeroUIProvider>
  </StrictMode>,
)
