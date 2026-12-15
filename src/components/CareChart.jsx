const number = value => value == null ? 'Недостаточно данных' : `${Number(value.toFixed(1)).toLocaleString('ru-RU')} дн.`;

export default function CareChart({ title, points, bars = false, unit = null }) {
  const valueLabel = unit ? value => value.toLocaleString('ru-RU') : number;
  if (!points.length) return <section><h3>{title}</h3><p>Недостаточно данных для графика.</p></section>;
  const max = Math.max(...points.map(p => p.value), 1), w = 600, h = 190;
  const x = i => 42 + (i + 0.5) * 542 / points.length, y = value => 145 - value / max * 115;
  return <section className='careChart'><h3>{title}</h3>
    <svg viewBox={`0 0 ${w} ${h}`} role='img' aria-label={title}>
      <path d='M38 20V145H590' fill='none' stroke='currentColor' opacity='.4' />
      <text x='4' y='30'>{Number(max.toFixed(1))}</text><text x='10' y='148'>0</text>
      {!bars && <polyline points={points.map((p, i) => `${x(i)},${y(p.value)}`).join(' ')} fill='none' stroke='#356648' strokeWidth='2' />}
      {points.map((p, i) => bars ? <rect key={p.label} x={x(i) - Math.min(20, 200 / points.length)} y={y(p.value)} width={Math.min(40, 400 / points.length)} height={145 - y(p.value)} fill='#527d5b'><title>{p.label}: {valueLabel(p.value)}</title></rect>
        : <circle key={`${p.label}-${i}`} cx={x(i)} cy={y(p.value)} r='3' fill='#356648'><title>{p.label}: {valueLabel(p.value)}</title></circle>)}
      <text x='40' y='177'>{points[0].label}</text><text x='585' y='177' textAnchor='end'>{points.at(-1).label}</text>
    </svg>
    <details><summary>Данные графика</summary><table><thead><tr><th>Дата</th><th>{unit || 'Интервал, дней'}</th></tr></thead><tbody>{points.map((p, i) => <tr key={i}><td>{p.label}</td><td>{Number(p.value.toFixed(1))}</td></tr>)}</tbody></table></details>
  </section>;
}
