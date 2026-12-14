import { expect, it } from 'vitest';
import { financePeriod, lisbonToday, matchesPeriod } from './FinancePeriod';

it('mantém agosto no ano civil e fora das duas épocas',()=>{
  const season=financePeriod('season','2026-09-01');
  expect(matchesPeriod(season,'2026-08-31')).toBe(false);
  expect(matchesPeriod(season,'2026-09')).toBe(true);
  expect(matchesPeriod(season,'2027-07-31')).toBe(true);
  expect(matchesPeriod(season,'2027-08-01')).toBe(false);
  expect(matchesPeriod(financePeriod('year','2027-01-01'),'2027-08-31')).toBe(true);
});
it('inclui fevereiro bissexto e respeita a meia-noite de Lisboa',()=>{
  expect(financePeriod('month','2028-02-01').to).toBe('2028-02-29');
  expect(financePeriod('quarter','2027-05-01')).toMatchObject({from:'2027-04-01',to:'2027-06-30'});
  expect(lisbonToday(new Date('2026-08-31T23:15:00Z'))).toBe('2026-09-01');
  expect(matchesPeriod(financePeriod('all'),null)).toBe(true);
});
