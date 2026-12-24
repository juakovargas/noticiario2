import AdminPageHeader from '@/Components/AdminPageHeader';
import Pagination from '@/Components/Pagination';
import { Button } from '@/Components/ui/button';
import { Card, CardContent } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { useTranslations } from '@/i18n/useTranslations';
import EditorLayout from '@/Layouts/EditorLayout';
import { platformName } from '@/lib/platforms';
import { useDateFormatter } from '@/lib/useDateFormatter';
import { Head, Link, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';

interface Publication {
    id: number;
    status: string;
    title: string;
    script_url: string;
    language: string | null;
    channel: { name: string; platform: string; url: string | null };
    location: string | null;
    text: string;
    video_url: string | null;
    download_url: string;
    can_publish: boolean;
    published_url: string | null;
    published_at: string | null;
}

interface Props {
    status: string;
    counts: Record<string, number>;
    publications: { data: Publication[]; links: Array<{ url: string | null; label: string; active: boolean }> };
}

export default function Index({ status, counts, publications }: Props): JSX.Element {
    const { t } = useTranslations();

    return (
        <EditorLayout>
            <Head title={t('publications.title')} />
            <AdminPageHeader title={t('publications.title')} description={t('publications.description')} />
            <p className="mb-4 text-sm text-slate-600 dark:text-slate-300">{t('publications.manual')}</p>

            <div className="mb-4 flex flex-wrap gap-2">
                {['pending', 'published', 'skipped'].map((item) => (
                    <Button key={item} asChild size="sm" variant={item === status ? 'default' : 'secondary'}>
                        <Link href={route('editor.publications.index', { status: item })}>{t(`publications.status.${item}`)} ({counts[item] ?? 0})</Link>
                    </Button>
                ))}
            </div>

            <div className="space-y-4">
                {publications.data.length === 0 && <p className="text-sm text-slate-500">{t('publications.empty')}</p>}
                {publications.data.map((publication) => <PublicationCard key={publication.id} publication={publication} />)}
            </div>
            <Pagination links={publications.links} />
        </EditorLayout>
    );
}

function PublicationCard({ publication }: { publication: Publication }): JSX.Element {
    const { t } = useTranslations();
    const { formatDateTime } = useDateFormatter();
    const [copied, setCopied] = useState(false);
    const textRef = useRef<HTMLTextAreaElement>(null);
    const form = useForm({ status: 'published', published_url: '' });

    const copy = async (): Promise<void> => {
        try {
            await navigator.clipboard.writeText(publication.text);
            setCopied(true);
        } catch {
            // Without permission the text is left selected, ready for Ctrl+C.
            textRef.current?.select();
        }
    };

    const save = (status: string): void => {
        form.transform((data) => ({ ...data, status }));
        form.put(route('editor.publications.update', publication.id), { preserveScroll: true });
    };

    return (
        <Card>
            <CardContent className="grid gap-5 pt-6 text-sm md:grid-cols-[200px_minmax(0,1fr)]">
                {publication.video_url
                    ? <video className="max-h-80 w-full rounded bg-slate-950" controls preload="metadata" src={publication.video_url} aria-label={publication.title} />
                    : <div />}
                <div className="space-y-3">
                    <div>
                        <Link className="font-semibold text-slate-950 hover:text-cyan-700 dark:text-white" href={publication.script_url}>{publication.title}</Link>
                        <p className="text-slate-500">
                            {publication.channel.name} · {platformName(publication.channel.platform, t)} · {publication.location} · {publication.language?.toUpperCase()}
                        </p>
                    </div>
                    <div>
                        <Label htmlFor={`text-${publication.id}`}>{t('publications.text')}</Label>
                        <textarea ref={textRef} id={`text-${publication.id}`} readOnly rows={7} value={publication.text} className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 dark:border-slate-700 dark:bg-slate-950" />
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button asChild size="sm" variant="secondary"><a href={publication.download_url}>{t('publications.download')}</a></Button>
                        <Button size="sm" variant="secondary" onClick={copy}>{t(copied ? 'publications.copied' : 'publications.copy')}</Button>
                        {publication.channel.url && (
                            <Button asChild size="sm" variant="secondary"><a href={publication.channel.url} target="_blank" rel="noreferrer">{t('publications.openChannel')}</a></Button>
                        )}
                    </div>

                    {publication.status === 'pending' ? (
                        <div className="space-y-2 border-t border-slate-200 pt-3 dark:border-slate-800">
                            {!publication.can_publish && <p className="text-amber-700">{t('publications.cannotPublish')}</p>}
                            <Label htmlFor={`url-${publication.id}`}>{t('publications.link')}</Label>
                            <Input id={`url-${publication.id}`} type="url" placeholder="https://" value={form.data.published_url} onChange={(event) => form.setData('published_url', event.target.value)} />
                            {form.errors.published_url && <p className="text-xs text-rose-600">{form.errors.published_url}</p>}
                            <div className="flex gap-2">
                                <Button size="sm" disabled={form.processing || !publication.can_publish} onClick={() => save('published')}>{t('publications.markPublished')}</Button>
                                <Button size="sm" variant="outline" disabled={form.processing} onClick={() => save('skipped')}>{t('publications.skip')}</Button>
                            </div>
                        </div>
                    ) : (
                        <div className="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-3 dark:border-slate-800">
                            {publication.published_at && <span>{formatDateTime(publication.published_at)}</span>}
                            {publication.published_url && <a className="text-cyan-700 underline" href={publication.published_url} target="_blank" rel="noreferrer">{t('publications.view')}</a>}
                            <Button size="sm" variant="outline" disabled={form.processing} onClick={() => save('pending')}>{t('publications.undo')}</Button>
                        </div>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}
