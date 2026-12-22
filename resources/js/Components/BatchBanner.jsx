import { StatusBadge, Notice } from '@/Components/UI';

export default function BatchBanner({ batch, blockReason, stageLabel }) {
    if (!batch) return null;
    return (
        <div className="mb-4 space-y-2">
            <div className="flex flex-wrap items-center gap-2 text-sm text-gray-600">
                <span className="font-semibold text-gray-800">{stageLabel}</span>
                <StatusBadge status={batch.status} />
            </div>
            {batch.status === 'returned' && batch.comment && <Notice tone="warning"><b>Returned by KASU:</b> {batch.comment}</Notice>}
            {blockReason && <Notice tone="info">{blockReason}</Notice>}
        </div>
    );
}
