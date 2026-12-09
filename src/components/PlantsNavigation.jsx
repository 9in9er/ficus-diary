import { NavLink } from 'react-router-dom';
import careIcon from '../i/icons/sprout.svg';

export default function PlantsNavigation({ dueCount = 0 }) {
  return <nav className='plantsNavigation' aria-label='Разделы растений'>
    <NavLink className='btn' to='/plants'>Мои растения</NavLink>
    <NavLink className='btn' to='/wishlist'>Вишлист</NavLink>
    <NavLink className='btn careNavigationLink' to='/care'><img src={careIcon} alt='' />Уход
      {dueCount > 0 && <span className='careNavigationCount' aria-label={`Требуют проверки: ${dueCount}`}>{dueCount}</span>}
    </NavLink>
  </nav>;
}
