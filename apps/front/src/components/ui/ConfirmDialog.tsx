import { useCallback, useRef, useState, type ReactNode } from 'react'
import { Button, Input, Modal, ModalBody, ModalContent, ModalFooter, ModalHeader } from '@heroui/react'

export interface ConfirmOptions {
  title: string
  /** 說清楚「會發生什麼」與影響範圍,不要只寫「確定嗎?」。 */
  body: ReactNode
  /** 有值時必須逐字輸入才能執行——不可逆操作用。打勾式確認會變成肌肉記憶,輸入式不會。 */
  phrase?: string
  confirmLabel?: string
  danger?: boolean
}

/**
 * Promise 版的二次確認對話框。
 *
 *   const { confirm, dialog } = useConfirm()
 *   if (!(await confirm({ title: '撤銷金鑰', body: …, phrase: key.name }))) return
 *   …
 *   return <>{dialog}</>
 */
export function useConfirm(): { confirm: (o: ConfirmOptions) => Promise<boolean>; dialog: ReactNode } {
  const [opts, setOpts] = useState<ConfirmOptions | null>(null)
  const [typed, setTyped] = useState('')
  const resolver = useRef<((ok: boolean) => void) | null>(null)

  const confirm = useCallback((o: ConfirmOptions) => {
    setTyped('')
    setOpts(o)
    return new Promise<boolean>((resolve) => {
      resolver.current = resolve
    })
  }, [])

  const close = (ok: boolean) => {
    resolver.current?.(ok)
    resolver.current = null
    setOpts(null)
  }

  const ready = !opts?.phrase || typed.trim() === opts.phrase

  const dialog = (
    <Modal isOpen={opts !== null} onClose={() => close(false)} size="md">
      <ModalContent>
        <ModalHeader>{opts?.title}</ModalHeader>
        <ModalBody>
          <div className="text-sm text-content-muted">{opts?.body}</div>
          {opts?.phrase && (
            <Input
              autoFocus
              label={`輸入「${opts.phrase}」以確認`}
              value={typed}
              onValueChange={setTyped}
              variant="bordered"
            />
          )}
        </ModalBody>
        <ModalFooter>
          <Button variant="light" onPress={() => close(false)}>
            取消
          </Button>
          <Button
            color={opts?.danger === false ? 'primary' : 'danger'}
            isDisabled={!ready}
            onPress={() => close(true)}
          >
            {opts?.confirmLabel ?? '確認執行'}
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )

  return { confirm, dialog }
}
