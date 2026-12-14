import { CircleAlert, CircleCheck } from 'lucide-react';

export function FieldError({
    name,
    message,
}: {
    name: string;
    message?: string;
}) {
    return message ? (
        <p
            id={`${name}-error`}
            className="mt-2 flex items-start gap-2 text-sm font-medium text-red-800"
            role="alert"
        >
            <CircleAlert size={17} className="mt-0.5 shrink-0" /> {message}
        </p>
    ) : null;
}

export function SuccessNotice({ message }: { message?: string | null }) {
    return message ? (
        <p
            className="mb-6 flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 font-medium text-emerald-900"
            role="status"
        >
            <CircleCheck size={20} className="mt-0.5 shrink-0" /> {message}
        </p>
    ) : null;
}
