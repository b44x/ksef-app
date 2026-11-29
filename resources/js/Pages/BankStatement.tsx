import { router } from '@inertiajs/react';
import { Landmark, Upload } from 'lucide-react';
import { useState } from 'react';
import { Button } from '../Components/Button';
import { Alert, Badge, Card, EmptyState, PageHeader, Table } from '../Components/Ui';
import { useT } from '../i18n';
import AppLayout from '../Layouts/AppLayout';
import { useMoney } from '../lib/format';

interface Row {
    line: number;
    date: string;
    amount: string;
    title: string;
    counterparty: string;
    match: {
        invoice_id: number;
        number: string;
        buyer: string;
        outstanding: string;
        confidence: 'high' | 'medium';
    } | null;
}

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** Upload a statement, look over what each incoming payment probably pays, confirm. Nothing is recorded before that. */
export default function BankStatement() {
    const t = useT();
    const money = useMoney();
    const [rows, setRows] = useState<Row[] | null>(null);
    const [chosen, setChosen] = useState<Set<number>>(new Set());
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const upload = async (file: File) => {
        setBusy(true);
        setError(null);
        const body = new FormData();
        body.append('file', file);
        try {
            const response = await fetch('/payments/import/preview', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
                body,
            });
            const data = await response.json();
            if (!response.ok) {
                setError(data.message ?? data.errors?.file?.[0] ?? t('The file could not be read.'));
                setRows(null);
            } else {
                const found = data.payments as Row[];
                setRows(found);
                // High-confidence matches are ticked; the doubtful ones wait for a decision.
                setChosen(new Set(found.filter((r) => r.match?.confidence === 'high').map((r) => r.line)));
            }
        } catch {
            setError(t('The file could not be read.'));
        } finally {
            setBusy(false);
        }
    };

    const toggle = (line: number) =>
        setChosen((c) => {
            const next = new Set(c);
            if (next.has(line)) next.delete(line);
            else next.add(line);
            return next;
        });

    const confirm = () => {
        const payments = (rows ?? [])
            .filter((r) => r.match && chosen.has(r.line))
            .map((r) => ({
                invoice_id: r.match!.invoice_id,
                amount: r.amount,
                paid_on: r.date,
                note: r.title.slice(0, 200),
            }));
        router.post('/payments/import/confirm', { payments });
    };

    return (
        <AppLayout>
            <PageHeader
                title={t('Payments from a bank statement')}
                description={t(
                    'Upload the statement as CSV. Each incoming payment is matched to an unpaid invoice; you confirm before anything is recorded.',
                )}
                actions={
                    <label className="inline-flex cursor-pointer">
                        <input
                            type="file"
                            accept=".csv,.txt,text/csv"
                            className="hidden"
                            onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])}
                        />
                        <span className="inline-flex h-10 items-center gap-2 rounded-lg border border-border-strong bg-surface px-4 text-sm font-medium shadow-card hover:bg-surface-muted">
                            <Upload className="size-4" />
                            {busy ? t('Reading…') : t('Choose a statement (CSV)')}
                        </span>
                    </label>
                }
            />

            {error && (
                <div className="mb-4">
                    <Alert tone="danger">{error}</Alert>
                </div>
            )}

            {rows === null ? (
                <Card>
                    <EmptyState
                        icon={<Landmark className="size-6" />}
                        title={t('No statement yet.')}
                        description={t(
                            'Export the history of your account from your bank as CSV. Columns: date, amount, title, payer.',
                        )}
                    />
                </Card>
            ) : (
                <>
                    <Card className="[&>div]:p-0">
                        <Table>
                            <thead>
                                <tr>
                                    <th />
                                    <th>{t('Date')}</th>
                                    <th className="text-right">{t('Amount')}</th>
                                    <th>{t('Title and payer')}</th>
                                    <th>{t('Pays invoice')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.line}>
                                        <td>
                                            <input
                                                type="checkbox"
                                                aria-label={t('Record this payment')}
                                                disabled={!r.match}
                                                checked={chosen.has(r.line)}
                                                onChange={() => toggle(r.line)}
                                                className="size-4 rounded border-border-strong accent-[var(--primary)]"
                                            />
                                        </td>
                                        <td className="tabular-nums text-muted">{r.date}</td>
                                        <td className="text-right font-medium tabular-nums">
                                            {money(r.amount, 'PLN')}
                                        </td>
                                        <td>
                                            <div className="max-w-md truncate">{r.title}</div>
                                            <div className="text-xs text-muted">{r.counterparty}</div>
                                        </td>
                                        <td>
                                            {r.match ? (
                                                <>
                                                    <a
                                                        href={`/invoices/${r.match.invoice_id}`}
                                                        className="font-medium text-primary hover:underline"
                                                    >
                                                        {r.match.number}
                                                    </a>
                                                    <Badge tone={r.match.confidence === 'high' ? 'success' : 'warning'}>
                                                        {r.match.confidence === 'high' ? t('sure') : t('check')}
                                                    </Badge>
                                                    <div className="text-xs text-muted">
                                                        {r.match.buyer} · {t('left')}{' '}
                                                        {money(r.match.outstanding, 'PLN')}
                                                    </div>
                                                </>
                                            ) : (
                                                <span className="text-sm text-muted">{t('No invoice found')}</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </Table>
                    </Card>
                    <div className="mt-4 flex items-center justify-between">
                        <span className="text-sm text-muted">
                            {t(':count of :total payments ticked', { count: chosen.size, total: rows.length })}
                        </span>
                        <Button onClick={confirm} disabled={chosen.size === 0}>
                            {t('Record the ticked payments')}
                        </Button>
                    </div>
                </>
            )}
        </AppLayout>
    );
}
