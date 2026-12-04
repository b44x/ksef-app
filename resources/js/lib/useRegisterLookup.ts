import { useState } from 'react';
import { useT } from '../i18n';

export interface RegisterEntry {
    name: string;
    nip: string;
    address_line1: string;
    address_line2: string;
    vat_status: string | null;
}

interface State {
    busy: boolean;
    message: string | null;
    tone: 'success' | 'warning';
}

/** Looks a company up by NIP in the Ministry of Finance's register; the caller decides which fields to fill. */
export function useRegisterLookup() {
    const t = useT();
    const [state, setState] = useState<State>({ busy: false, message: null, tone: 'success' });

    const run = async (nip: string, onFound: (entry: RegisterEntry) => void) => {
        setState({ busy: true, message: null, tone: 'success' });
        try {
            const response = await fetch(`/contractors/lookup?nip=${encodeURIComponent(nip)}`, {
                headers: { Accept: 'application/json' },
            });
            const body = await response.json();
            if (!response.ok) {
                setState({
                    busy: false,
                    message: body.message ?? t('The register could not be reached.'),
                    tone: 'warning',
                });
                return;
            }
            onFound(body as RegisterEntry);
            setState({
                busy: false,
                message: body.vat_status ? `${t('VAT status')}: ${body.vat_status}` : t('Found in the register.'),
                tone: body.vat_status === 'Czynny' ? 'success' : 'warning',
            });
        } catch {
            setState({ busy: false, message: t('The register could not be reached.'), tone: 'warning' });
        }
    };

    return { lookup: state, run };
}
