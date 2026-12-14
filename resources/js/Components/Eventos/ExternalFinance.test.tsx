import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import axios from 'axios';
import { ExternalFinance } from './ExternalFinance';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

it('não compensa a dívida individual com o excedente de um clube', async () => {
    const row = { members: [], receipts: [], expected: 500, documents: 0 };
    vi.mocked(axios.get).mockResolvedValue({data:{
        rates:{base:500,races:0,starts:0,relays:0}, candidates:[],
        rows:[
            {...row, id:'club', name:'ABC', club:true, paid:700, relays:1},
            {...row, id:'solo', name:'Rita', club:false, paid:300, documents:1},
        ],
    }});
    vi.mocked(axios.post).mockResolvedValue({});
    render(<ExternalFinance id="event" revision={0}/>);
    fireEvent.click(screen.getByText('Conferência das inscrições'));
    expect((await screen.findByText('Por cobrir')).textContent).toContain('2,00');
    expect(screen.getByText('Excedente').textContent).toContain('2,00');
    fireEvent.click(screen.getByText('ABC'));
    fireEvent.change(screen.getByLabelText('Estafetas do clube'),{target:{value:'2'}});
    fireEvent.click(screen.getByText('Guardar'));
    await waitFor(()=>expect(axios.post).toHaveBeenCalledWith('/eventos/event/financeiro-externo',
      {action:'counts',entry:'club',relays:'2'}));
});
