import '../css/app.css';

import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import type { ComponentType, ReactNode } from 'react';
import { ConfirmProvider } from './Components/Confirm';

const pages = import.meta.glob<{ default: ComponentType }>('./Pages/**/*.tsx', { eager: true });

createInertiaApp({
    title: (title) => (title ? `${title} · KSeF App` : 'KSeF App'),
    resolve: (name) => {
        const page = pages[`./Pages/${name}.tsx`];
        if (!page) {
            throw new Error(`Unknown page: ${name}`);
        }
        // Every page can ask "are you sure?" in the app's own dialog (see Components/Confirm).
        const component = page.default as ComponentType & { layout?: (page: ReactNode) => ReactNode };
        component.layout ??= (children: ReactNode) => <ConfirmProvider>{children}</ConfirmProvider>;

        return component;
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
});
