import { router } from '@inertiajs/react';
import { ScrollText } from 'lucide-react';
import { useState } from 'react';
import { Input, Select } from '../Components/Form';
import { Card, EmptyState, PageHeader, Table } from '../Components/Ui';
import { useT } from '../i18n';
import AppLayout from '../Layouts/AppLayout';
import { useMoney } from '../lib/format';

interface Log {
    id: number;
    at: string;
    user: string | null;
    event: string;
    subject: string | null;
    context: Record<string, string | number | boolean | null>;
}

interface Props {
    logs: { data: Log[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { q: string; event: string };
}

export default function Audit({ logs, filters }: Props) {
    const t = useT();
    const money = useMoney();
    const [q, setQ] = useState(filters.q);

    const names: Record<string, string> = {
        'invoice.issued': t('Invoice issued'),
        'invoice.sent': t('Invoice handed to KSeF'),
        'invoice.accepted': t('Invoice accepted by KSeF'),
        'invoice.rejected': t('Invoice rejected by KSeF'),
        'invoice.deleted': t('Invoice deleted'),
        'invoice.emailed': t('Invoice sent by e-mail'),
        'payment.recorded': t('Payment recorded'),
        'payment.deleted': t('Payment deleted'),
        'company.saved': t('Company settings saved'),
        'mail_server.changed': t('Mail server changed'),
        'mail_server.removed': t('Mail server removed'),
        'backup.downloaded': t('Backup downloaded'),
    };
    const go = (patch: Partial<Props['filters']>) =>
        router.get('/audit', { ...filters, ...patch }, { preserveScroll: true, preserveState: true });
    const detail = (l: Log): string => {
        const c = l.context;
        if (l.event.startsWith('payment') && c.amount)
            return `${money(String(c.amount))}${c.paid_on ? ` · ${c.paid_on}` : ''}`;
        if (l.event === 'invoice.emailed' && c.to) return String(c.to);
        if (l.event.startsWith('invoice.') && c.gross) return money(String(c.gross), String(c.currency ?? 'PLN'));
        if (l.event === 'company.saved') return `${c.environment} · ${c.auth_method}`;
        return '';
    };

    return (
        <AppLayout>
            <PageHeader
                title={t('Audit log')}
                description={t('What happened to the books and the settings, and when. It cannot be edited.')}
            />

            <div className="mb-4 flex flex-wrap gap-3">
                <form
                    className="w-full sm:w-72"
                    onSubmit={(e) => {
                        e.preventDefault();
                        go({ q });
                    }}
                >
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder={t('Search by invoice number')}
                        aria-label={t('Search by invoice number')}
                    />
                </form>
                <div className="w-52">
                    <Select
                        value={filters.event}
                        onChange={(e) => go({ event: e.target.value })}
                        aria-label={t('Kind of event')}
                    >
                        <option value="">{t('All events')}</option>
                        <option value="invoice">{t('Invoices')}</option>
                        <option value="payment">{t('Payments')}</option>
                        <option value="company">{t('Settings')}</option>
                        <option value="mail_server">{t('Mail server')}</option>
                        <option value="backup">{t('Backups')}</option>
                    </Select>
                </div>
            </div>

            <Card className="[&>div]:p-0">
                {logs.data.length === 0 ? (
                    <EmptyState
                        icon={<ScrollText className="size-6" />}
                        title={t('Nothing recorded yet.')}
                        description={t('Issuing, sending, payments and settings changes appear here.')}
                    />
                ) : (
                    <Table>
                        <thead>
                            <tr>
                                <th>{t('When')}</th>
                                <th>{t('What')}</th>
                                <th>{t('Subject')}</th>
                                <th>{t('Details')}</th>
                                <th>{t('Who')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {logs.data.map((l) => (
                                <tr key={l.id}>
                                    <td className="whitespace-nowrap tabular-nums text-muted">
                                        {new Date(l.at).toLocaleString()}
                                    </td>
                                    <td className="font-medium">{names[l.event] ?? l.event}</td>
                                    <td>{l.subject}</td>
                                    <td className="tabular-nums text-muted">{detail(l)}</td>
                                    <td className="text-muted">{l.user ?? t('Automatic')}</td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </Card>

            {logs.links.length > 3 && (
                <nav className="mt-4 flex flex-wrap gap-1" aria-label={t('Pages')}>
                    {logs.links.map((link, i) => (
                        <button
                            key={i}
                            type="button"
                            disabled={!link.url}
                            onClick={() => link.url && router.get(link.url, {}, { preserveScroll: true })}
                            className={`rounded-md border px-3 py-1 text-sm ${link.active ? 'border-primary bg-primary-soft text-primary' : 'border-border text-muted'} disabled:opacity-40`}
                            dangerouslySetInnerHTML={{ __html: link.label }}
                        />
                    ))}
                </nav>
            )}
        </AppLayout>
    );
}
