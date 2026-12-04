import { router, useForm } from '@inertiajs/react';
import { useConfirm } from './Confirm';
import { useT } from '../i18n';
import { Button } from './Button';
import { Field, Input, Select } from './Form';
import { Card } from './Ui';

export interface MailServer {
    host: string;
    port: number;
    encryption: string;
    username: string;
    has_password: boolean;
    from_address: string;
    from_name: string;
}

/** The mail server for invoices and summaries. Without one the server's own settings (MAIL_*) are used. */
export function MailServerCard({ server, companyEmail }: { server: MailServer | null; companyEmail: string }) {
    const t = useT();
    const confirm = useConfirm();
    const form = useForm({
        host: server?.host ?? '',
        port: String(server?.port ?? 587),
        encryption: server?.encryption ?? 'tls',
        username: server?.username ?? '',
        password: '',
        from_address: server?.from_address ?? companyEmail,
        from_name: server?.from_name ?? '',
    });

    return (
        <Card
            title={t('Mail server')}
            description={t(
                'Invoices and summaries are sent through it. Leave it unset to use the server settings (MAIL_*).',
            )}
            className="mt-6"
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/company/mail-server', {
                        preserveScroll: true,
                        onSuccess: () => form.setData('password', ''),
                    });
                }}
            >
                <div className="grid gap-4 sm:grid-cols-3">
                    <Field label={t('Server')} error={form.errors.host} className="sm:col-span-2">
                        <Input
                            placeholder="smtp.example.com"
                            value={form.data.host}
                            onChange={(e) => form.setData('host', e.target.value)}
                        />
                    </Field>
                    <Field label={t('Port')} error={form.errors.port}>
                        <Input
                            inputMode="numeric"
                            value={form.data.port}
                            onChange={(e) => form.setData('port', e.target.value.replace(/\D/g, ''))}
                        />
                    </Field>
                </div>
                <div className="grid gap-4 sm:grid-cols-3">
                    <Field label={t('Encryption')} error={form.errors.encryption}>
                        <Select
                            value={form.data.encryption}
                            onChange={(e) => form.setData('encryption', e.target.value)}
                        >
                            <option value="tls">STARTTLS (587)</option>
                            <option value="ssl">SSL/TLS (465)</option>
                            <option value="none">{t('None')}</option>
                        </Select>
                    </Field>
                    <Field label={t('Login')} error={form.errors.username}>
                        <Input
                            autoComplete="off"
                            value={form.data.username}
                            onChange={(e) => form.setData('username', e.target.value)}
                        />
                    </Field>
                    <Field
                        label={t('Password')}
                        error={form.errors.password}
                        hint={server?.has_password ? t('Saved. Leave empty to keep it.') : undefined}
                    >
                        <Input
                            type="password"
                            autoComplete="new-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                        />
                    </Field>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t('Sender address')} error={form.errors.from_address}>
                        <Input
                            type="email"
                            value={form.data.from_address}
                            onChange={(e) => form.setData('from_address', e.target.value)}
                        />
                    </Field>
                    <Field label={t('Sender name')} error={form.errors.from_name} hint={t('Empty: the company name.')}>
                        <Input
                            value={form.data.from_name}
                            onChange={(e) => form.setData('from_name', e.target.value)}
                        />
                    </Field>
                </div>
                <div className="flex justify-end gap-2">
                    {server && (
                        <Button
                            variant="ghost"
                            onClick={() =>
                                confirm(t('Remove the mail server?'), () =>
                                    router.put('/company/mail-server', { remove: true }, { preserveScroll: true }),
                                )
                            }
                        >
                            {t('Remove')}
                        </Button>
                    )}
                    <Button type="submit" disabled={form.processing || form.data.host === ''}>
                        {t('Save')}
                    </Button>
                </div>
            </form>
        </Card>
    );
}
