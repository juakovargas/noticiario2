import AdminPageHeader from '@/Components/AdminPageHeader';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { useTranslations } from '@/i18n/useTranslations';
import EditorLayout from '@/Layouts/EditorLayout';
import { platformName } from '@/lib/platforms';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEvent, ReactNode, useRef, useState } from 'react';

interface Option { id: number; name: string; }

interface Channel {
    id: number;
    name: string;
    platform: string;
    url: string | null;
    location_id: number;
    language_id: number | null;
    video_format: string;
    is_active: boolean;
    pending_count: number;
    location: Option | null;
    language: Option | null;
}

interface Props { channels: Channel[]; locations: Option[]; languages: Option[]; platforms: string[]; }

const selectClass = 'h-10 w-full rounded-md border border-slate-300 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-950';

export default function Index({ channels, locations, languages, platforms }: Props): JSX.Element {
    const { t } = useTranslations();
    const [editingId, setEditingId] = useState<number | null>(null);
    const formRef = useRef<HTMLFormElement>(null);
    const form = useForm({ name: '', platform: platforms[0], url: '', location_id: '', language_id: '', video_format: 'vertical', is_active: true });

    const stopEditing = (): void => {
        setEditingId(null);
        form.reset();
        form.clearErrors();
    };

    const edit = (channel: Channel): void => {
        setEditingId(channel.id);
        form.clearErrors();
        form.setData({
            name: channel.name,
            platform: channel.platform,
            url: channel.url ?? '',
            location_id: String(channel.location_id),
            language_id: channel.language_id ? String(channel.language_id) : '',
            video_format: channel.video_format,
            is_active: channel.is_active,
        });
        formRef.current?.scrollIntoView({ behavior: 'smooth' });
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: stopEditing };

        if (editingId) form.put(route('editor.social-channels.update', editingId), options);
        else form.post(route('editor.social-channels.store'), options);
    };

    const destroy = (channel: Channel): void => {
        if (window.confirm(t('channels.confirmDelete'))) {
            router.delete(route('editor.social-channels.destroy', channel.id), { preserveScroll: true, onSuccess: stopEditing });
        }
    };

    return (
        <EditorLayout>
            <Head title={t('channels.title')} />
            <AdminPageHeader title={t('channels.title')} description={t('channels.description')} />

            <Card className="mb-6">
                <CardHeader><CardTitle>{t(editingId ? 'channels.edit' : 'channels.new')}</CardTitle></CardHeader>
                <CardContent>
                    <form ref={formRef} onSubmit={submit} className="space-y-4">
                        <div className="grid gap-4 md:grid-cols-3">
                            <Field id="name" label={t('channels.name')} error={form.errors.name}>
                                <Input id="name" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                            </Field>
                            <Field id="platform" label={t('channels.platform')} error={form.errors.platform}>
                                <select id="platform" className={selectClass} value={form.data.platform} onChange={(event) => form.setData('platform', event.target.value)}>
                                    {platforms.map((platform) => <option key={platform} value={platform}>{platformName(platform, t)}</option>)}
                                </select>
                            </Field>
                            <Field id="url" label={t('channels.url')} error={form.errors.url}>
                                <Input id="url" type="url" placeholder="https://" value={form.data.url} onChange={(event) => form.setData('url', event.target.value)} />
                            </Field>
                            <Field id="location_id" label={t('channels.location')} error={form.errors.location_id}>
                                <select id="location_id" className={selectClass} value={form.data.location_id} onChange={(event) => form.setData('location_id', event.target.value)}>
                                    <option value="">{t('channels.choose')}</option>
                                    {locations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
                                </select>
                            </Field>
                            <Field id="language_id" label={t('channels.language')} error={form.errors.language_id}>
                                <select id="language_id" className={selectClass} value={form.data.language_id} onChange={(event) => form.setData('language_id', event.target.value)}>
                                    <option value="">{t('channels.anyLanguage')}</option>
                                    {languages.map((language) => <option key={language.id} value={language.id}>{language.name}</option>)}
                                </select>
                            </Field>
                            <Field id="video_format" label={t('channels.format')} error={form.errors.video_format}>
                                <select id="video_format" className={selectClass} value={form.data.video_format} onChange={(event) => form.setData('video_format', event.target.value)}>
                                    <option value="vertical">{t('channels.vertical')}</option>
                                    <option value="horizontal">{t('channels.horizontal')}</option>
                                </select>
                            </Field>
                        </div>
                        <p className="text-xs text-slate-500">{t('channels.fallback')}</p>
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={form.data.is_active} onChange={(event) => form.setData('is_active', event.target.checked)} />
                            {t('channels.active')}
                        </label>
                        <div className="flex gap-2">
                            <Button type="submit" disabled={form.processing}>{t('channels.save')}</Button>
                            {editingId && <Button type="button" variant="secondary" onClick={stopEditing}>{t('channels.cancel')}</Button>}
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {channels.length === 0 && <p className="text-sm text-slate-500">{t('channels.empty')}</p>}
                {channels.map((channel) => (
                    <Card key={channel.id}>
                        <CardContent className="space-y-3 pt-6 text-sm">
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <p className="font-semibold text-slate-950 dark:text-white">{channel.name}</p>
                                    <p className="text-slate-500">{platformName(channel.platform, t)}</p>
                                </div>
                                <Badge variant={channel.is_active ? 'success' : 'outline'}>{t(channel.is_active ? 'channels.active' : 'channels.inactive')}</Badge>
                            </div>
                            <p>{channel.location?.name} · {channel.language?.name ?? t('channels.anyLanguage')} · {t(`channels.${channel.video_format}`)}</p>
                            <p>{t('channels.pending')}: {channel.pending_count}</p>
                            <div className="flex gap-2">
                                <Button size="sm" variant="secondary" onClick={() => edit(channel)}>{t('channels.editAction')}</Button>
                                <Button size="sm" variant="destructive" onClick={() => destroy(channel)}>{t('channels.delete')}</Button>
                            </div>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </EditorLayout>
    );
}

function Field({ id, label, error, children }: { id: string; label: string; error?: string; children: ReactNode }): JSX.Element {
    return (
        <div className="space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {error && <p className="text-xs text-rose-600">{error}</p>}
        </div>
    );
}
