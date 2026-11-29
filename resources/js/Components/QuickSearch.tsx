import { router } from '@inertiajs/react';
import { FileText, Inbox, Package, Search, Users } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useT } from '../i18n';
import { Dialog } from './Dialog';

interface Result {
    type: 'invoice' | 'purchase' | 'contractor' | 'product';
    title: string;
    hint: string;
    url: string;
}

const icons = { invoice: FileText, purchase: Inbox, contractor: Users, product: Package };

/** ⌘K / Ctrl+K: find an invoice, a purchase invoice, a contractor or a product by typing, and go there. */
export function QuickSearch({ open, onClose }: { open: boolean; onClose: () => void }) {
    const t = useT();
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<Result[]>([]);
    const [active, setActive] = useState(0);
    const input = useRef<HTMLInputElement>(null);

    // The dialog puts the focus on its close button; the field is what the person wants to type in.
    useEffect(() => {
        if (!open) return;
        const timer = setTimeout(() => input.current?.focus(), 50);
        return () => clearTimeout(timer);
    }, [open]);

    useEffect(() => {
        if (query.trim().length < 2) {
            return;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(`/search?q=${encodeURIComponent(query.trim())}`, {
                signal: controller.signal,
                headers: { Accept: 'application/json' },
            })
                .then((r) => (r.ok ? r.json() : { results: [] }))
                .then((data: { results: Result[] }) => {
                    setResults(data.results);
                    setActive(0);
                })
                .catch(() => undefined);
        }, 200);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [query]);

    const shown = query.trim().length < 2 ? [] : results;
    const go = (r: Result) => {
        onClose();
        setQuery('');
        router.visit(r.url);
    };

    return (
        <Dialog open={open} onClose={onClose} title={t('Search')}>
            <div className="space-y-3">
                <div className="relative">
                    <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" />
                    <input
                        ref={input}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'ArrowDown') {
                                e.preventDefault();
                                setActive((a) => Math.min(a + 1, shown.length - 1));
                            } else if (e.key === 'ArrowUp') {
                                e.preventDefault();
                                setActive((a) => Math.max(a - 1, 0));
                            } else if (e.key === 'Enter' && shown[active]) {
                                go(shown[active]);
                            }
                        }}
                        placeholder={t('Invoice number, buyer, NIP, product…')}
                        aria-label={t('Search')}
                        className="h-11 w-full rounded-lg border border-border-strong bg-surface pl-10 pr-3 text-sm outline-none focus:border-primary"
                    />
                </div>
                {query.trim().length >= 2 && shown.length === 0 && (
                    <p className="px-1 text-sm text-muted">{t('Nothing matches.')}</p>
                )}
                <ul className="max-h-80 space-y-0.5 overflow-auto" role="listbox">
                    {shown.map((r, i) => {
                        const Icon = icons[r.type];
                        return (
                            <li key={`${r.type}-${r.url}-${i}`} role="option" aria-selected={i === active}>
                                <button
                                    type="button"
                                    onClick={() => go(r)}
                                    onMouseEnter={() => setActive(i)}
                                    className={`flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm ${i === active ? 'bg-primary-soft' : ''}`}
                                >
                                    <Icon className="size-4 shrink-0 text-muted" />
                                    <span className="font-medium">{r.title}</span>
                                    <span className="truncate text-muted">{r.hint}</span>
                                </button>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </Dialog>
    );
}
