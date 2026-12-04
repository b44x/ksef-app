import { FilePlus2, FileText, Search } from 'lucide-react';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ButtonLink } from '../Components/Button';
import { Input } from '../Components/Form';
import { Badge, Card, EmptyState, PageHeader, Table } from '../Components/Ui';
import { useT } from '../i18n';
import AppLayout from '../Layouts/AppLayout';
import { useMoney } from '../lib/format';
import { useCanWrite } from '../lib/useCanWrite';

type Tone = 'warning' | 'primary' | 'success' | 'danger' | 'neutral';

interface Row {
    id: number;
    number: string | null;
    status: string;
    status_label: string;
    status_tone: Tone;
    offline: boolean;
    offline_deadline: string | null;
    issue_date: string;
    contractor: string;
    currency: string;
    gross: string;
    payment_status: string | null;
    payment_label: string | null;
    payment_tone: Tone | null;
    outstanding: string | null;
    due_date: string | null;
    overdue: boolean;
    is_correction: boolean;
    is_proforma: boolean;
}

type Filter = 'all' | 'draft' | 'unpaid' | 'overdue' | 'paid' | 'problems' | 'proforma';

interface Props {
    invoices: {
        data: Row[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
        from: number | null;
        to: number | null;
    };
    filters: { filter: Filter; q: string };
    counts: Record<Filter, number>;
    total: number;
}

export default function Invoices({ invoices, filters, counts, total }: Props) {
    const t = useT();
    const money = useMoney();
    const canWrite = useCanWrite();
    const [query, setQuery] = useState(filters.q);
    const go = (patch: Partial<Props['filters']>) =>
        router.get(
            '/invoices',
            { filter: filters.filter, q: filters.q, ...patch },
            { preserveScroll: true, preserveState: true, replace: true },
        );

    const tabs: { key: Filter; label: string }[] = [
        { key: 'all', label: t('All') },
        { key: 'draft', label: t('Drafts') },
        { key: 'unpaid', label: t('Unpaid') },
        { key: 'overdue', label: t('Overdue') },
        { key: 'paid', label: t('Paid') },
        { key: 'problems', label: t('Needs attention') },
        { key: 'proforma', label: t('Proforma') },
    ];

    return (
        <AppLayout>
            <PageHeader
                title={t('Invoices')}
                description={t('Everything you issue, from drafts to what KSeF accepted.')}
                actions={
                    canWrite && (
                        <ButtonLink href="/invoices/create">
                            <FilePlus2 className="size-4" />
                            {t('New invoice')}
                        </ButtonLink>
                    )
                }
            />

            {total > 0 && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap gap-1.5" role="tablist" aria-label={t('Filter')}>
                        {tabs.map((f) => (
                            <button
                                key={f.key}
                                type="button"
                                role="tab"
                                aria-selected={filters.filter === f.key}
                                onClick={() => go({ filter: f.key })}
                                className={`rounded-full border px-3 py-1 text-sm transition-colors ${filters.filter === f.key ? 'border-primary bg-primary-soft font-medium text-primary' : 'border-border text-muted hover:bg-surface-muted'}`}
                            >
                                {f.label}
                                <span className="ml-1.5 tabular-nums font-normal">{counts[f.key]}</span>
                            </button>
                        ))}
                    </div>
                    <form
                        className="relative w-full sm:w-64"
                        onSubmit={(e) => {
                            e.preventDefault();
                            go({ q: query });
                        }}
                    >
                        <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" />
                        <Input
                            className="pl-9"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('Search by number or buyer')}
                            aria-label={t('Search by number or buyer')}
                        />
                    </form>
                </div>
            )}

            <Card className="[&>div]:p-0">
                {total === 0 ? (
                    <EmptyState
                        icon={<FileText className="size-6" />}
                        title={t('No invoices yet.')}
                        description={t('Create the first one; it stays a draft until you issue it.')}
                        action={<ButtonLink href="/invoices/create">{t('New invoice')}</ButtonLink>}
                    />
                ) : invoices.data.length === 0 ? (
                    <EmptyState
                        icon={<Search className="size-6" />}
                        title={t('Nothing matches.')}
                        description={t('Try another filter or search.')}
                    />
                ) : (
                    <Table>
                        <thead>
                            <tr>
                                <th>{t('Number')}</th>
                                <th>{t('Issue date')}</th>
                                <th>{t('Buyer')}</th>
                                <th className="text-right">{t('Gross')}</th>
                                <th>{t('Payment')}</th>
                                <th>{t('Status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {invoices.data.map((i) => (
                                <tr key={i.id}>
                                    <td>
                                        <a
                                            href={`/invoices/${i.id}`}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {i.number ?? t('Draft')}
                                        </a>
                                        {i.is_correction && (
                                            <span className="ml-2 text-xs text-muted">{t('correction')}</span>
                                        )}
                                    </td>
                                    <td className="tabular-nums text-muted">{i.issue_date}</td>
                                    <td>{i.contractor}</td>
                                    <td className="text-right font-medium tabular-nums">
                                        {money(i.gross, i.currency)}
                                    </td>
                                    <td>
                                        {i.payment_label && (
                                            <>
                                                <Badge tone={i.overdue ? 'danger' : (i.payment_tone ?? 'neutral')}>
                                                    {i.overdue ? t('Overdue') : i.payment_label}
                                                </Badge>
                                                {i.due_date && i.payment_status !== 'paid' && (
                                                    <span className="ml-2 text-xs tabular-nums text-muted">
                                                        {t('due')} {i.due_date}
                                                    </span>
                                                )}
                                            </>
                                        )}
                                    </td>
                                    <td>
                                        <Badge tone={i.status_tone}>{i.status_label}</Badge>
                                        {i.offline && (
                                            <span className="ml-2 text-xs text-muted">
                                                {t('offline')}
                                                {i.offline_deadline
                                                    ? ` · ${t('deliver by')} ${i.offline_deadline}`
                                                    : ''}
                                            </span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </Card>

            {invoices.links.length > 3 && (
                <nav className="mt-4 flex flex-wrap items-center justify-between gap-2" aria-label={t('Pages')}>
                    <span className="text-sm text-muted">
                        {t(':from–:to of :total', {
                            from: invoices.from ?? 0,
                            to: invoices.to ?? 0,
                            total: invoices.total,
                        })}
                    </span>
                    <div className="flex flex-wrap gap-1">
                        {invoices.links.map((link, i) => (
                            <button
                                key={i}
                                type="button"
                                disabled={!link.url}
                                onClick={() =>
                                    link.url && router.get(link.url, {}, { preserveScroll: true, preserveState: true })
                                }
                                className={`rounded-md border px-3 py-1 text-sm ${link.active ? 'border-primary bg-primary-soft text-primary' : 'border-border text-muted'} disabled:opacity-40`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                </nav>
            )}
        </AppLayout>
    );
}
