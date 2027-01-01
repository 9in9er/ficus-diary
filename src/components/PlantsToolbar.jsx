import PlantsPageHeader from './PlantsPageHeader';
import sproutIcon from '../i/icons/sprout.svg';
import hiddenIcon from '../i/icons/eye-off.svg';
import shovelIcon from '../i/icons/shovel.svg';
import trashIcon from '../i/icons/trash.svg';
import { ReactComponent as GridThreeIcon } from '../i/icons/grid-3-columns.svg';
import { ReactComponent as GridFourIcon } from '../i/icons/grid-4-columns.svg';
import { ReactComponent as GridFiveIcon } from '../i/icons/grid-5-columns.svg';
import { ReactComponent as GridEightIcon } from '../i/icons/grid-8-columns.svg';
import { ReactComponent as GridOneIcon } from '../i/icons/grid-1-column.svg';
import { ReactComponent as GridTwoIcon } from '../i/icons/grid-2-columns.svg';
import '../styles/PlantsToolbar.scss';

export function PlantSearch({ value, onChange, disabled = false }) {
    return (
        <div className='searchGroup'>
            <input className='searchInput' type='search' placeholder='Поиск по названию...' aria-label='Поиск растений по названию' value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
            {value && <button type='button' disabled={disabled} className='btn clearSearch' onClick={() => onChange('')} aria-label='Очистить поиск'>×</button>}
        </div>
    );
}

function ToolbarIcon({ name }) {
    const paths = {
        plus: <path d='M12 5v14M5 12h14' />,
        chevron: <path d='m6 9 6 6 6-6' />,
    };
    return <svg viewBox='0 0 24 24' fill='none' stroke='currentColor' strokeWidth='1.7' strokeLinecap='round' strokeLinejoin='round' aria-hidden='true' focusable='false'>{paths[name]}</svg>;
}

function GridControls({ mobile, value, onChange, compactColumns, regularColumns }) {
    const icons = { 2: GridTwoIcon, 3: GridThreeIcon, 4: GridFourIcon, 5: GridFiveIcon };
    const choices = mobile ? [
        { value: false, Icon: GridOneIcon, label: 'Обычный вид: 1 карточка в ряду' },
        { value: true, Icon: GridTwoIcon, label: 'Компактный вид: 2 карточки в ряду' },
    ] : [
        ...regularColumns.map((columns, index) => ({
            value: columns,
            Icon: icons[columns],
            label: `${index === 0 ? 'Крупные' : 'Средние'}: ${columns} ${columns === 5 ? 'карточек' : 'карточки'} в ряду`,
        })),
        ...(compactColumns ? [{ value: 8, Icon: GridEightIcon, label: `Компактные: ${compactColumns} карточек в ряду` }] : []),
    ];
    return (
        <div className={`gridControls gridControls--${mobile ? 'mobile' : 'desktop'}`} role='group' aria-label={mobile ? 'Вид карточек на телефоне' : 'Вид карточек'}>
            {choices.map(({ value: choice, Icon, label }) => (
                <button key={String(choice)} type='button' className={`btn btnGridColumns ${value === choice ? 'btnGridColumns--active' : ''}`} aria-pressed={value === choice} aria-label={label} title={label} onClick={() => onChange(choice)}>
                    <Icon aria-hidden='true' focusable='false' />
                </button>
            ))}
        </div>
    );
}

export default function PlantsToolbar({
    isWishlist = false,
    careDueCount = 0,
    count,
    trashCount,
    showArchive = false,
    setShowArchive,
    showSold = false,
    onAdd,
    searchQuery,
    setSearchQuery,
    sortMode,
    sortDirection = 'desc',
    sortPending = false,
    setSortMode,
    showOnlyHidden,
    showOnlyCheckDue = false,
    setShowOnlyCheckDue,
    setShowOnlyHidden,
    showOnlyNeedReplant,
    setShowOnlyNeedReplant,
    showTrash,
    setShowTrash,
    gridColumns,
    compactColumns = 8,
    regularColumns = [3, 4],
    setGridColumns,
    mobileCompact,
    setMobileCompact,
    archiveAvailable = true,
    trashSortOnly = false,
    onShowAll,
}) {
    const descending = sortDirection === 'desc';
    const toggleLabel = descending ? 'Сортировать по возрастанию' : 'Сортировать по убыванию';
    const showAll = !showOnlyCheckDue && !showOnlyHidden && !showOnlyNeedReplant && !showTrash && !showArchive;
    return (
        <section className='plantsToolbar' aria-label={isWishlist ? 'Управление вишлистом' : 'Управление растениями'}>
            <PlantsPageHeader count={count} careDueCount={careDueCount}>
                <button className='btn btnAddPlant' type='button' onClick={onAdd} aria-label={isWishlist ? 'Добавить в вишлист' : 'Добавить растение'}><ToolbarIcon name='plus' />Добавить</button>
            </PlantsPageHeader>
            <div className={`plantsToolbarControls ${isWishlist ? 'plantsToolbarControls--wishlist' : ''}`}>
                <PlantSearch value={searchQuery} onChange={setSearchQuery} />
                <div className='sortControls'>
                    <div className='sortField'>
                        <select disabled={sortPending} aria-label='Сортировать растения' value={sortMode} onChange={(e) => setSortMode(e.target.value)}>
                            {trashSortOnly ? <option value='date'>Дата удаления</option> : showSold ? <>
                                <option value='recent'>Дата продажи</option>
                                <option value='priceAsc'>Цена продажи</option>
                            </> : <option value='date'>Добавление</option>}
                            {!trashSortOnly && <option value='name'>Название</option>}
                            {!trashSortOnly && !isWishlist && !showSold && <option value='watering'>Полив</option>}
                            {!trashSortOnly && !isWishlist && !showSold && !showTrash && <option value='check'>Срок проверки</option>}
                        </select>
                        <ToolbarIcon name='chevron' />
                    </div>
                    <button className='btn sortDirection' disabled={sortPending} type='button' aria-label={toggleLabel} title={toggleLabel}
                        onClick={() => setSortMode(sortMode, descending ? 'asc' : 'desc')}>
                        <span aria-hidden='true'>{descending ? '↓' : '↑'}</span>
                    </button>
                </div>
                <GridControls value={gridColumns} onChange={setGridColumns} compactColumns={isWishlist ? null : compactColumns} regularColumns={regularColumns} />
                {!isWishlist && <GridControls mobile value={mobileCompact} onChange={setMobileCompact} />}
            </div>
            <div className='plantsToolbarFilters' role='group' aria-label='Фильтры растений'>
                <button className={`btn filterChip ${showAll ? 'filterChip--active' : ''}`} type='button' aria-pressed={showAll} onClick={() => { if (onShowAll) { onShowAll(); return; } setShowOnlyCheckDue?.(false); setShowOnlyHidden(false); setShowOnlyNeedReplant(false); setShowTrash(false); setShowArchive?.(false); }}>
                    <img className='filterIcon' src={sproutIcon} alt='' /><span className='desktopLabel'>{isWishlist ? 'Все желания' : 'Все растения'}</span><span className='mobileLabel'>Все</span>
                </button>
                {!isWishlist && <><button className={`btn filterChip ${showOnlyHidden && !showTrash && !showArchive ? 'filterChip--active' : ''}`} type='button' aria-pressed={showOnlyHidden && !showTrash && !showArchive} onClick={() => { setShowOnlyHidden(!showOnlyHidden); setShowTrash(false); setShowArchive?.(false); }}>
                    <img className='filterIcon' src={hiddenIcon} alt='' />Скрытые
                </button>
                <button className={`btn filterChip ${showOnlyNeedReplant && !showTrash && !showArchive ? 'filterChip--active' : ''}`} type='button' aria-pressed={showOnlyNeedReplant && !showTrash && !showArchive} onClick={() => { setShowOnlyNeedReplant(!showOnlyNeedReplant); setShowTrash(false); setShowArchive?.(false); }}>
                    <img className='filterIcon' src={shovelIcon} alt='' /><span className='desktopLabel'>На пересадку</span><span className='mobileLabel'>Пересадка</span>
                </button>
                <button className={`btn filterChip ${showOnlyCheckDue && !showTrash && !showArchive ? 'filterChip--active' : ''}`} type='button' aria-pressed={showOnlyCheckDue && !showTrash && !showArchive} onClick={() => { setShowOnlyCheckDue?.(!showOnlyCheckDue); setShowTrash(false); setShowArchive?.(false); }}>
                    Пора проверить грунт
                </button></>}
                <div className='trashFilter'>
                    <button className={`btn filterChip ${(setShowArchive ? showArchive : showTrash) ? 'filterChip--active' : ''}`} type='button' disabled={!archiveAvailable} title={!archiveAvailable ? 'Будет доступно на следующем этапе' : undefined} aria-pressed={setShowArchive ? showArchive : showTrash} onClick={() => setShowArchive ? setShowArchive(!showArchive) : setShowTrash(!showTrash)}>
                        <img className='filterIcon' src={trashIcon} alt='' />{!archiveAvailable ? 'Корзина (позже)' : setShowArchive ? 'Архив' : trashCount === undefined ? 'Корзина' : `Корзина · ${trashCount}`}
                    </button>
                </div>
            </div>
        </section>
    );
}
