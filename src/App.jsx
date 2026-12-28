import './styles/Fonts.scss';
import './styles/Base.scss';
import './styles/App.scss';
import { BrowserRouter, Routes, Route, Navigate, Outlet } from 'react-router-dom';
import AuthScreen from './components/AuthScreen';
import PlantsPage from './components/PlantsPage';
import AccountPage from './components/AccountPage';
import { AuthProvider } from './contexts/AuthContext';
import AuthGuard from './components/AuthGuard';
import YandexMetrika from './components/YandexMetrika';
import CarePage from './components/CarePage';
import { PlantsProvider } from './hooks/usePlants';

function PlantsLayout() {
  return <AuthGuard><PlantsProvider><Outlet /></PlantsProvider></AuthGuard>;
}

function App() {
  return (
    <BrowserRouter>
      <AuthProvider>
        <YandexMetrika />
        <Routes>
          <Route path='/login' element={<AuthScreen />} />
          <Route element={<PlantsLayout />}>
            <Route path='/plants' element={<PlantsPage />} />
            <Route path='/wishlist' element={<PlantsPage key='wishlist' isWishlist />} />
            <Route path='/care' element={<CarePage />} />
          </Route>
          <Route
            path='/account'
            element={
              <AuthGuard>
                <AccountPage />
              </AuthGuard>
            }
          />
          <Route path='/' element={<Navigate to='/plants' replace />} />
        </Routes>
      </AuthProvider>
    </BrowserRouter>
  );
}

export default App;
