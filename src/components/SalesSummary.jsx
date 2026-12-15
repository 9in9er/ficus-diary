import { formatMoney, formatDifference, salesSummary } from '../utils/plantSales';
import { exactMoney } from '../utils/decimalMoney';

export default function SalesSummary({ plants, sqlMode = false, serverSummary, loading, error, onRetry }) {
  if (sqlMode && (!serverSummary || error)) return <section className='salesSummary' aria-label='Сводка продаж'>{error ? <p role='alert'>{error} <button onClick={onRetry}>Повторить сводку</button></p> : <p role='status'>{loading ? 'Загружаем сводку…' : 'Сводка пока не загружена.'}</p>}</section>;
  const summary = sqlMode ? serverSummary : salesSummary(plants);
  const differenceUnknown = sqlMode && summary.count > 0 && (summary.incomplete === summary.count || summary.missingSalePrice > 0);
  return <section className='salesSummary' aria-label='Сводка продаж'>
    <div className='salesSummaryMain'>
      <p>Получено с продаж<strong>{sqlMode ? summary.count > 0 && summary.missingSalePrice === summary.count ? 'не указана' : exactMoney(summary.revenue) : formatMoney(summary.revenue)}</strong></p>
      <p>Продано растений<strong>{summary.count}</strong></p>
    </div>
    <div className='salesSummaryDetails'>
      <span>Стоимость покупки: {sqlMode ? summary.count > 0 && summary.incomplete === summary.count ? 'не указана' : exactMoney(summary.purchase) : formatMoney(summary.purchase)}</span>
      <span className={(sqlMode ? !differenceUnknown && summary.difference.startsWith('-') : summary.difference < 0) ? 'saleDifference--negative' : 'saleDifference--positive'}>Разница: {sqlMode ? differenceUnknown ? 'недостаточно данных' : exactMoney(summary.difference, true) : formatDifference(summary.difference)}</span>
    </div>
    {sqlMode && <div className='salesSummaryDetails'>
      <span>Приобретено за период: {summary.acquiredCount}</span>
      <span>Стоимость приобретений: {summary.acquisitionCost == null ? 'не указана' : exactMoney(summary.acquisitionCost)}</span>
    </div>}
    {sqlMode && summary.incompleteData && <p className='saleHint'>Финансовые данные за период неполные.{summary.missingAcquisitionPrice > 0 && ' У части растений отсутствует цена приобретения.'}{summary.missingAcquisitionDate > 0 && ' У части растений отсутствует дата приобретения.'}</p>}
    {!!summary.incomplete && <p className='saleHint'>Расчёт разницы неполный: учтены только растения с известной ценой покупки.</p>}
    {sqlMode && summary.missingSalePrice > 0 && <p className='saleHint'>Часть цен продажи отсутствует. Сумма включает известные цены, для расчёта разницы данных недостаточно.</p>}
  </section>;
}
