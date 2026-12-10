import { Link } from 'react-router-dom';
import Header from './Header';
import PlantsNavigation from './PlantsNavigation';
import '../styles/PlantsToolbar.scss';

export default function PlantsPageHeader({ count, careDueCount = 0, children }) {
  return <>
    <div className='plantsToolbarHeader'>
      <Header showCount count={count} compact />
      <div className='plantsToolbarActions'>
        {children}
        <Link className='btn btnAccount' to='/account' aria-label='Личный кабинет' title='Личный кабинет'>
          <svg viewBox='0 0 24 24' fill='none' stroke='currentColor' strokeWidth='1.7' strokeLinecap='round' strokeLinejoin='round' aria-hidden='true' focusable='false'>
            <circle cx='12' cy='7' r='3.5' /><path d='M4.5 21v-2a7.5 7.5 0 0 1 15 0v2' />
          </svg>
        </Link>
      </div>
    </div>
    <PlantsNavigation dueCount={careDueCount} />
  </>;
}
