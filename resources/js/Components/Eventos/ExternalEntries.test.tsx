import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import axios from 'axios';
import { ExternalEntries } from './ExternalEntries';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

it('regista um atleta individual sem criar nem selecionar um clube', async () => {
    const data = { parties: [], entries: [], admin: false };
    vi.mocked(axios.get).mockResolvedValue({ data });
    vi.mocked(axios.post).mockResolvedValue({ data });
    render(<ExternalEntries id="prova" areas={['inscricoes']} />);
    const name = await screen.findByLabelText('Nome');
    fireEvent.change(name, { target: { value: 'Rita' } });
    fireEvent.click(screen.getByText('Inscrever atleta'));
    await waitFor(() => expect(axios.post).toHaveBeenCalledWith('/eventos/prova/externos',
        expect.objectContaining({ name: 'Rita', kind: 'athlete', club_id: null, action: 'register' })));
    expect(screen.queryByText('Documentos Wintouch')).toBeNull();
});
