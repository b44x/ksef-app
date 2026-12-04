import { router, useForm, usePage } from '@inertiajs/react';
import { Copy, Plug, Plus, Send, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '../Components/Button';
import { Dialog } from '../Components/Dialog';
import { Field, Input } from '../Components/Form';
import { Alert, Badge, Card, PageHeader, Table } from '../Components/Ui';
import { useConfirm } from '../Components/Confirm';
import { useT } from '../i18n';
import AppLayout from '../Layouts/AppLayout';
import type { SharedProps } from '../types';

interface Props {
    tokens: {
        id: number;
        name: string;
        prefix: string;
        can_write: boolean;
        last_used_at: string | null;
        created_at: string | null;
    }[];
    newToken: string | null;
    webhooks: {
        id: number;
        url: string;
        events: string[];
        active: boolean;
        last_delivery_at: string | null;
        last_status: number | null;
        last_error: string | null;
    }[];
    events: string[];
    apiBase: string;
}

export default function Integrations({ tokens, newToken, webhooks, events, apiBase }: Props) {
    const t = useT();
    const confirm = useConfirm();
    const { errors } = usePage<SharedProps>().props as SharedProps & { errors: Record<string, string> };
    const [adding, setAdding] = useState(false);
    const tokenForm = useForm({ name: '', can_write: false });
    const hookForm = useForm({ url: '', events: ['invoice.accepted', 'invoice.rejected'] as string[] });
    const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : '—');

    return (
        <AppLayout>
            <PageHeader
                title={t('Integrations')}
                description={t('Let other programs read your invoices, and tell them when something happens.')}
            />

            {newToken && (
                <div className="mb-6">
                    <Alert tone="warning">
                        <div className="font-medium">{t('Copy it now: it is shown only once.')}</div>
                        <div className="mt-2 flex items-center gap-2">
                            <code className="break-all rounded bg-white/60 px-2 py-1 font-mono text-sm text-text">
                                {newToken}
                            </code>
                            <button
                                type="button"
                                onClick={() => navigator.clipboard?.writeText(newToken)}
                                aria-label={t('Copy')}
                                className="rounded p-1 hover:bg-black/5"
                            >
                                <Copy className="size-4" />
                            </button>
                        </div>
                    </Alert>
                </div>
            )}

            <Card
                title={t('API tokens')}
                description={t(
                    'Access to this company: read invoices, contractors, products and purchases; a token may also create drafts.',
                )}
                className="mb-6"
            >
                <form
                    className="mb-4 flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        tokenForm.post('/integrations/tokens', {
                            preserveScroll: true,
                            onSuccess: () => tokenForm.reset(),
                        });
                    }}
                >
                    <Input
                        className="min-w-0 basis-full sm:flex-1 sm:basis-0"
                        placeholder={t('What it is for, e.g. Accounting program')}
                        value={tokenForm.data.name}
                        onChange={(e) => tokenForm.setData('name', e.target.value)}
                        aria-label={t('Name')}
                    />
                    <label className="flex shrink-0 items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={tokenForm.data.can_write}
                            onChange={(e) => tokenForm.setData('can_write', e.target.checked)}
                        />
                        {t('May create drafts')}
                    </label>
                    <Button type="submit" disabled={tokenForm.processing || tokenForm.data.name.trim() === ''}>
                        <Plus className="size-4" />
                        {t('Make a token')}
                    </Button>
                </form>
                {tokens.length > 0 && (
                    <Table>
                        <thead>
                            <tr>
                                <th>{t('Name')}</th>
                                <th>{t('Token')}</th>
                                <th>{t('Last used')}</th>
                                <th />
                            </tr>
                        </thead>
                        <tbody>
                            {tokens.map((k) => (
                                <tr key={k.id}>
                                    <td className="font-medium">{k.name}</td>
                                    <td className="font-mono text-sm text-muted">
                                        {k.prefix}…{k.can_write && <Badge tone="warning">{t('drafts')}</Badge>}
                                    </td>
                                    <td className="tabular-nums text-muted">{when(k.last_used_at)}</td>
                                    <td className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                confirm(
                                                    t('Revoke this token? Programs that use it stop working.'),
                                                    () =>
                                                        router.delete(`/integrations/tokens/${k.id}`, {
                                                            preserveScroll: true,
                                                        }),
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4" />
                                            <span className="sr-only">{t('Revoke')}</span>
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
                <pre className="mt-4 overflow-auto rounded-lg bg-surface-muted p-3 font-mono text-xs leading-relaxed">
                    {`curl -H "Authorization: Bearer <token>" ${apiBase}/invoices?filter=unpaid
GET /invoices  /invoices/{id}  /invoices/{id}/pdf  /contractors  /products  /purchases
POST /invoices (a draft; needs a token that may create drafts)`}
                </pre>
            </Card>

            <Card
                title={t('Webhooks')}
                description={t('We call your address with a signed JSON message when something happens.')}
                action={
                    <Button variant="secondary" size="sm" onClick={() => setAdding(true)}>
                        <Plus className="size-4" />
                        {t('Add a webhook')}
                    </Button>
                }
            >
                {webhooks.length === 0 ? (
                    <p className="text-sm text-muted">{t('No webhooks yet.')}</p>
                ) : (
                    <Table>
                        <thead>
                            <tr>
                                <th>{t('Address')}</th>
                                <th>{t('Events')}</th>
                                <th>{t('Last delivery')}</th>
                                <th />
                            </tr>
                        </thead>
                        <tbody>
                            {webhooks.map((w) => (
                                <tr key={w.id}>
                                    <td className="max-w-xs truncate font-mono text-sm">{w.url}</td>
                                    <td className="text-xs text-muted">{w.events.join(', ')}</td>
                                    <td className="text-sm">
                                        <span className="tabular-nums text-muted">{when(w.last_delivery_at)}</span>{' '}
                                        {w.last_status !== null && (
                                            <Badge tone={w.last_status < 300 ? 'success' : 'danger'}>
                                                {w.last_status}
                                            </Badge>
                                        )}
                                        {w.last_error && <div className="text-xs text-danger">{w.last_error}</div>}
                                    </td>
                                    <td>
                                        <div className="flex justify-end gap-1">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    router.post(
                                                        `/integrations/webhooks/${w.id}/test`,
                                                        {},
                                                        { preserveScroll: true },
                                                    )
                                                }
                                            >
                                                <Send className="size-4" />
                                                <span className="sr-only">{t('Send a test')}</span>
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    confirm(t('Delete this webhook?'), () =>
                                                        router.delete(`/integrations/webhooks/${w.id}`, {
                                                            preserveScroll: true,
                                                        }),
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-4" />
                                                <span className="sr-only">{t('Delete')}</span>
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
                <p className="mt-4 text-xs text-muted">
                    {t(
                        'Each message carries X-Ksef-Signature: sha256=HMAC of the body with the secret. Answer with 2xx; failures are retried.',
                    )}
                </p>
            </Card>

            <Dialog open={adding} onClose={() => setAdding(false)} title={t('Add a webhook')}>
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        hookForm.post('/integrations/webhooks', {
                            preserveScroll: true,
                            onSuccess: () => setAdding(false),
                        });
                    }}
                >
                    {errors.url && <Alert tone="danger">{errors.url}</Alert>}
                    <Field label={t('Address (https)')} error={hookForm.errors.url}>
                        <Input
                            placeholder="https://example.com/hooks/ksef"
                            value={hookForm.data.url}
                            onChange={(e) => hookForm.setData('url', e.target.value)}
                        />
                    </Field>
                    <fieldset className="space-y-1.5">
                        <legend className="mb-1 text-sm font-medium">{t('Events')}</legend>
                        {events.map((ev) => (
                            <label key={ev} className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="size-4 rounded border-border-strong accent-[var(--primary)]"
                                    checked={hookForm.data.events.includes(ev)}
                                    onChange={(e) =>
                                        hookForm.setData(
                                            'events',
                                            e.target.checked
                                                ? [...hookForm.data.events, ev]
                                                : hookForm.data.events.filter((x) => x !== ev),
                                        )
                                    }
                                />
                                <code className="text-xs">{ev}</code>
                            </label>
                        ))}
                    </fieldset>
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setAdding(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                hookForm.processing || hookForm.data.url === '' || hookForm.data.events.length === 0
                            }
                        >
                            <Plug className="size-4" />
                            {t('Add')}
                        </Button>
                    </div>
                </form>
            </Dialog>
        </AppLayout>
    );
}
