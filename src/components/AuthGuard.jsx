import { useAuth } from '../hooks/useAuth';
import { Navigate } from 'react-router-dom';

import leafPreloader from '../i/leaf.svg';

function AuthGuard({ children }) {
    const { user, authLoading, authError, retrySession } = useAuth();

    if (authError) return <div role='alert'>Не удалось проверить сессию. <button onClick={retrySession}>Повторить проверку</button></div>;

    if (authLoading) {
        return (
        <div className='preloader'>
            <div className="preloaderWrap">
            <img src={leafPreloader} className='leaf' alt='загрузка...' />
            </div>
        </div>
        );
    }

    if (!user) {
        return <Navigate to='/login' replace />
    }

    return children;
}

export default AuthGuard;
