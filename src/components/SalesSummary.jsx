import { exactMoney } from '../utils/decimalMoney';

export default function SalesSummary({ serverSummary: summary, loading, error, onRetry }) {
  if (!summary || error) return <section className='salesSummary' aria-label='Сводка продаж'>{error ? <p role='alert'>{error} <button onClick={onRetry}>Повторить сводку</button></p> : <p role='status'>{loading ? 'Загружаем сводку…' : 'Сводка пока не загружена.'}</p>}</section>;

  const differenceUnknown = summary.count > 0 && (summary.incomplete === summary.count || summary.missingSalePrice > 0);
  return <section className='salesSummary' aria-label='Сводка продаж'>
    <div className='salesSummaryMain'>
      <p>Получено с продаж<strong>{summary.count > 0 && summary.missingSalePrice === summary.count ? 'не указана' : exactMoney(summary.revenue)}</strong></p>
      <p>Продано растений<strong>{summary.count}</strong></p>
    </div>
    <div className='salesSummaryDetails'>
      <span>Стоимость покупки: {summary.count > 0 && summary.incomplete === summary.count ? 'не указана' : exactMoney(summary.purchase)}</span>
      <span className={(!differenceUnknown && summary.difference.startsWith('-')) ? 'saleDifference--negative' : 'saleDifference--positive'}>Разница: {differenceUnknown ? 'недостаточно данных' : exactMoney(summary.difference, true)}</span>
    </div>
    {<div className='salesSummaryDetails'>
      <span>Приобретено за период: {summary.acquiredCount}</span>
      <span>Стоимость приобретений: {summary.acquisitionCost == null ? 'не указана' : exactMoney(summary.acquisitionCost)}</span>
    </div>}
    {summary.incompleteData && <p className='saleHint'>Финансовые данные за период неполные.{summary.missingAcquisitionPrice > 0 && ' У части растений отсутствует цена приобретения.'}{summary.missingAcquisitionDate > 0 && ' У части растений отсутствует дата приобретения.'}</p>}
    {!!summary.incomplete && <p className='saleHint'>Расчёт разницы неполный: учтены только растения с известной ценой покупки.</p>}
    {summary.missingSalePrice > 0 && <p className='saleHint'>Часть цен продажи отсутствует. Сумма включает известные цены, для расчёта разницы данных недостаточно.</p>}
  </section>;
}
