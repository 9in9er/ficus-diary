import { useAuth } from '../hooks/useAuth';
import { Navigate } from 'react-router-dom';

import leafPreloader from '../i/leaf.svg';

function AuthGuard({ children }) {
    const { user, authLoading, authError, retrySession, retainGuardState } = useAuth();

    const failure = authError && <div role='alert'>Не удалось проверить сессию. <button onClick={retrySession}>Повторить проверку</button></div>;
    // Keep an existing account's unsaved forms in memory while a background
    // network check fails. They stay hidden and become inaccessible to input.
    if (user && retainGuardState) return <>{failure}<div style={{ display: authError || authLoading ? 'none' : 'contents' }} aria-hidden={!!authError || authLoading || undefined}>{children}</div></>;
    if (authError) return failure;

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
