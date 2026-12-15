import type * as Sheet from 'xlsx';

export function seasonHistory(X: typeof Sheet, book: Sheet.WorkBook) {
  const rows = (name:string, headers:Record<number,string>) => {
    const sheet = book.Sheets[name];
    if (!sheet) throw Error('Falta a folha ' + name);
    const data = X.utils.sheet_to_json<unknown[]>(sheet,{header:1, raw:true, defval:null, blankrows:true});
    for (const [col,label] of Object.entries(headers)) {
      if (String(data[0]?.[Number(col)]).trim() !== label) throw Error('Verifique os cabeçalhos de ' + name);
    }
    return data.slice(1);
  };
  const old = rows('2526',{1:'Executante',3:'Inscrição 25/26',5:'Fatura',38:'Fatura'});
  const next = rows('2627',{2:'Transitado 26/27',3:'Descrição do transito'});
  const bank = rows('Conciliação',{0:'Data Mov.',3:'Valor',5:'registado'});
  const cents = (value:unknown) => typeof value==='number' && Number.isFinite(value) ? Math.round(value*100) : null;
  const text = (value:unknown) => String(value??'').trim();
  const lines = old.flatMap((r,i) => {
    const name=text(r[0]);
    if (!name) return [];
    return Array.from({length:12},(_,n) => {
      const col=3+n*3;
      const month=n===0?'inscrição':n<5?'2025-'+String(n+8).padStart(2,'0'):'2026-'+String(n-4).padStart(2,'0');
      return {row:i+2,name,payer:text(r[1]),month,due:cents(r[col]),paid:cents(r[col+1]),receipt:text(r[col+2])};
    }).filter(l=>l.receipt || l.paid || l.due);
  });
  const carry=next.flatMap((r,i)=>r[2] || r[3] ? [{row:i+2,name:text(r[0]),amount:cents(r[2]),description:text(r[3])}] : []);
  const payments=bank.flatMap((r,i)=>{
    const refs=text(r[5]);
    if (!/\d{3}/.test(refs)) return [];
    const d=typeof r[0]==='number'?X.SSF.parse_date_code(r[0]):null;
    const date=d?[d.y,String(d.m).padStart(2,'0'),String(d.d).padStart(2,'0')].join('-'):text(r[0]).slice(0,10);
    if(date>='2026-09-01' && /^\d{4}-\d\d-\d\d$/.test(date)) return [];
    return [{row:i+2,date,amount:cents(r[3]),refs}];
  });
  if (!lines.length || !payments.length) throw Error('Não foram encontradas linhas de histórico.');
  return {lines,carry,payments};
}
