import { createContext, type ReactNode, useCallback, useContext, useState } from 'react';
import { useT } from '../i18n';
import { Button } from './Button';
import { Dialog } from './Dialog';

interface Options {
    /** The label of the confirming button; "Delete" suits most. */
    confirmLabel?: string;
    /** "danger" for what cannot be undone, "primary" for the rest. */
    tone?: 'danger' | 'primary';
}

type Ask = (message: string, action: () => void, options?: Options) => void;

const ConfirmContext = createContext<Ask>((message, action) => {
    // Outside the provider (a test, a stray render) the browser's own dialog is still better than doing nothing.
    if (window.confirm(message)) action();
});

/** Asks before something that cannot be undone, in the app's own dialog instead of the browser's. */
export const useConfirm = () => useContext(ConfirmContext);

interface Pending {
    message: string;
    action: () => void;
    options: Options;
}

export function ConfirmProvider({ children }: { children: ReactNode }) {
    const t = useT();
    const [pending, setPending] = useState<Pending | null>(null);
    const ask = useCallback<Ask>((message, action, options = {}) => setPending({ message, action, options }), []);
    const close = () => setPending(null);

    return (
        <ConfirmContext.Provider value={ask}>
            {children}
            <Dialog open={pending !== null} onClose={close} title={t('Are you sure?')}>
                <p className="text-sm">{pending?.message}</p>
                <div className="mt-6 flex justify-end gap-2">
                    <Button variant="secondary" onClick={close}>
                        {t('Cancel')}
                    </Button>
                    <Button
                        className={pending?.options.tone === 'primary' ? '' : 'bg-danger! hover:bg-danger/90!'}
                        autoFocus
                        onClick={() => {
                            const run = pending?.action;
                            close();
                            run?.();
                        }}
                    >
                        {pending?.options.confirmLabel ?? t('Delete')}
                    </Button>
                </div>
            </Dialog>
        </ConfirmContext.Provider>
    );
}
