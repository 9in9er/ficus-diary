export function cents(value: string): bigint {
  if (!/^-?\d+(?:\.\d{1,2})?$/.test(value)) throw new Error('Invalid decimal money');
  const negative = value.startsWith('-'), [whole, fraction = ''] = value.replace(/^-/, '').split('.');
  return (BigInt(whole) * BigInt(100) + BigInt(fraction.padEnd(2, '0'))) * BigInt(negative ? -1 : 1);
}
export function decimalDifference(sale: string | null, purchase: string | null): string | null {
  if (sale === null || purchase === null || !/^-?\d+(?:\.\d{1,2})?$/.test(sale) || !/^-?\d+(?:\.\d{1,2})?$/.test(purchase)) return null;
  const value = cents(sale) - cents(purchase), absolute = value < BigInt(0) ? -value : value;
  return (value < BigInt(0) ? '-' : '') + (absolute / BigInt(100)).toString() + '.' + (absolute % BigInt(100)).toString().padStart(2, '0');
}
export function exactMoney(value: string | null, signed = false): string {
  if (value === null || value === '') return 'не указана';
  if (!/^-?\d+(?:\.\d{1,2})?$/.test(value)) return value; // retained legacy wishlist text
  const amount = cents(value), negative = amount < BigInt(0), absolute = negative ? -amount : amount;
  const whole = (absolute / BigInt(100)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
  const fraction = (absolute % BigInt(100)).toString().padStart(2, '0').replace(/0+$/, '');
  return (negative ? '−' : signed && amount > BigInt(0) ? '+' : '') + whole + (fraction ? ',' + fraction : '') + ' ₽';
}
