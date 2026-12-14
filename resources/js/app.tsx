import { createInertiaApp } from '@inertiajs/react';

const configuredName = import.meta.env.VITE_APP_NAME;
const appName =
    configuredName && configuredName !== 'Laravel'
        ? configuredName
        : 'Trip AMG';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    progress: {
        color: '#4B5563',
    },
});
