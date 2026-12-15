import { expect, it } from 'vitest';
import * as X from 'xlsx';
import { seasonHistory } from './seasonHistory';

it('usa a época da folha, separa setembro de julho e exclui o extrato corrente',()=>{
  const book=X.utils.book_new();
  const header=Array(39).fill('');
  header[1]='Executante';header[3]='Inscrição 25/26';header[5]=header[38]='Fatura';
  const athlete=Array(39).fill('');
  athlete[0]='Exemplo';athlete[6]=athlete[7]=30;athlete[8]=100;
  athlete[36]=athlete[37]=35;athlete[38]=101;
  X.utils.book_append_sheet(book,X.utils.aoa_to_sheet([header,athlete]),'2526');
  X.utils.book_append_sheet(book,X.utils.aoa_to_sheet([['','','Transitado 26/27','Descrição do transito'],['Exemplo','',-25,'Julho']]),'2627');
  X.utils.book_append_sheet(book,X.utils.aoa_to_sheet([['Data Mov.','','','Valor','','registado'],
    ['2026-07-30','','',65,'','100+101'],['2026-09-01','','',35,'','101']]),'Conciliação');
  const data=seasonHistory(X,book);
  expect(data.lines.map(l=>l.month)).toEqual(['2025-09','2026-07']);
  expect(data.carry[0].amount).toBe(-2500);
  expect(data.payments.map(p=>p.amount)).toEqual([6500]);
});
