import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Field, Input, PageHeader } from '@/Components/UI';

const LABELS = {
    letter_admission_subject: 'Admission letter: heading',
    letter_admission_body: 'Admission letter: text',
    letter_twc_subject: 'To Whom It May Concern: heading',
    letter_twc_body: 'To Whom It May Concern: text',
    letter_signatory_title: 'Signed by (signatory title)',
};

export default function Wording({ wording, defaults, placeholders }) {
    const form = useForm(wording);
    const save = () => form.put(route('admin.letters.wording.update'), { preserveScroll: true });
    return (
        <AppLayout title="Letter wording">
            <Head title="Letter wording" />
            <PageHeader title="Letter wording" subtitle="The text of the admission and To Whom It May Concern letters. Leave a blank line between paragraphs."
                actions={<><Link href={route('letters.index')} className="btn-secondary">Back to letters</Link><button className="btn-primary" disabled={form.processing} onClick={save}>Save wording</button></>} />
            <Card className="mb-4">
                <p className="text-sm text-gray-600">These placeholders are replaced with the student's details: {placeholders.map((p) => <code key={p} className="mx-0.5 rounded bg-gray-100 px-1 text-xs">{p}</code>)}. {'{session}'} is the entry session. The letter heading, reference number, date, student details table, signature and QR code are added automatically.</p>
                <p className="mt-2 text-sm text-gray-600">The signature comes from Signatories: the signatory whose title contains the "Signed by" text, in the latest session.</p>
            </Card>
            <div className="grid gap-4 xl:grid-cols-2">
                {Object.keys(LABELS).map((k) => (
                    <Card key={k} title={LABELS[k]} actions={form.data[k] !== defaults[k] && <button className="text-xs font-semibold text-gray-500 hover:underline" onClick={() => form.setData(k, defaults[k])}>Use default</button>}>
                        <Field error={form.errors[k]}>
                            {k.endsWith('_body')
                                ? <textarea className="input min-h-[14rem] w-full font-serif text-sm leading-relaxed" value={form.data[k]} onChange={(e) => form.setData(k, e.target.value)} />
                                : <Input value={form.data[k]} onChange={(e) => form.setData(k, e.target.value)} />}
                        </Field>
                    </Card>
                ))}
            </div>
        </AppLayout>
    );
}
