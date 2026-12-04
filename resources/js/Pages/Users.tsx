import { router, useForm, usePage } from '@inertiajs/react';
import { KeyRound, Plus, Trash2, UserCog } from 'lucide-react';
import { useState } from 'react';
import { Button } from '../Components/Button';
import { Dialog } from '../Components/Dialog';
import { Field, Input, Select } from '../Components/Form';
import { Alert, Badge, Card, PageHeader, Table } from '../Components/Ui';
import { useConfirm } from '../Components/Confirm';
import { useT } from '../i18n';
import AppLayout from '../Layouts/AppLayout';
import type { SharedProps } from '../types';

interface User {
    id: number;
    name: string;
    email: string;
    role: string;
}

export default function Users({ users, me }: { users: User[]; me: number }) {
    const t = useT();
    const confirm = useConfirm();
    const { errors } = usePage<SharedProps>().props as SharedProps & { errors: Record<string, string> };
    const [adding, setAdding] = useState(false);
    const [resetting, setResetting] = useState<User | null>(null);
    const form = useForm({ name: '', email: '', role: 'accountant', password: '' });
    const reset = useForm({ password: '' });

    return (
        <AppLayout>
            <PageHeader
                title={t('Users')}
                description={t(
                    'Who can sign in. An accountant can look at the books and download documents, nothing else.',
                )}
                actions={
                    <Button onClick={() => setAdding(true)}>
                        <Plus className="size-4" />
                        {t('Add a user')}
                    </Button>
                }
            />
            {errors.users && (
                <div className="mb-4">
                    <Alert tone="danger">{errors.users}</Alert>
                </div>
            )}
            <Card className="[&>div]:p-0">
                <Table>
                    <thead>
                        <tr>
                            <th>{t('Name')}</th>
                            <th>{t('Email')}</th>
                            <th>{t('Role')}</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {users.map((u) => (
                            <tr key={u.id}>
                                <td className="font-medium">
                                    {u.name} {u.id === me && <span className="text-xs text-muted">({t('you')})</span>}
                                </td>
                                <td className="text-muted">{u.email}</td>
                                <td>
                                    <Badge tone={u.role === 'owner' ? 'primary' : 'neutral'}>
                                        {u.role === 'owner' ? t('Owner') : t('Accountant')}
                                    </Badge>
                                </td>
                                <td>
                                    <div className="flex justify-end gap-1">
                                        <Button variant="ghost" size="sm" onClick={() => setResetting(u)}>
                                            <KeyRound className="size-4" />
                                            <span className="sr-only">{t('Change the password')}</span>
                                        </Button>
                                        {u.id !== me && (
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    confirm(t('Delete :name?', { name: u.name }), () =>
                                                        router.delete(`/users/${u.id}`, { preserveScroll: true }),
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-4" />
                                                <span className="sr-only">{t('Delete')}</span>
                                            </Button>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            </Card>

            <Dialog open={adding} onClose={() => setAdding(false)} title={t('Add a user')}>
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/users', {
                            preserveScroll: true,
                            onSuccess: () => {
                                setAdding(false);
                                form.reset();
                            },
                        });
                    }}
                >
                    <Field label={t('Name')} error={form.errors.name}>
                        <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    </Field>
                    <Field label={t('Email')} error={form.errors.email}>
                        <Input
                            type="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                        />
                    </Field>
                    <Field
                        label={t('Role')}
                        error={form.errors.role}
                        hint={t('An accountant can only look: no issuing, no settings.')}
                    >
                        <Select value={form.data.role} onChange={(e) => form.setData('role', e.target.value)}>
                            <option value="accountant">{t('Accountant')}</option>
                            <option value="owner">{t('Owner')}</option>
                        </Select>
                    </Field>
                    <Field
                        label={t('Password')}
                        error={form.errors.password}
                        hint={t('At least 10 characters. Give it to the person safely.')}
                    >
                        <Input
                            type="password"
                            autoComplete="new-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                        />
                    </Field>
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setAdding(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            <UserCog className="size-4" />
                            {t('Create the account')}
                        </Button>
                    </div>
                </form>
            </Dialog>

            <Dialog open={resetting !== null} onClose={() => setResetting(null)} title={t('Change the password')}>
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        reset.put(`/users/${resetting?.id}/password`, {
                            preserveScroll: true,
                            onSuccess: () => {
                                setResetting(null);
                                reset.reset();
                            },
                        });
                    }}
                >
                    <p className="text-sm text-muted">{resetting?.name}</p>
                    <Field label={t('New password')} error={reset.errors.password}>
                        <Input
                            type="password"
                            autoComplete="new-password"
                            value={reset.data.password}
                            onChange={(e) => reset.setData('password', e.target.value)}
                        />
                    </Field>
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setResetting(null)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={reset.processing}>
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            </Dialog>
        </AppLayout>
    );
}
