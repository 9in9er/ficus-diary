import { createContext } from 'react';

export const AuthContext = createContext(null);

export function AuthProvider({ children }) {
  if (process.env.REACT_APP_BACKEND && !['firebase', 'sql-local'].includes(process.env.REACT_APP_BACKEND)) throw new Error('Unknown backend mode');
  // Loading one provider never initializes the other backend's SDK or caches.
  const Provider = process.env.REACT_APP_BACKEND === 'sql-local'
    ? require('../sql/SqlAuthProvider').default
    : require('./FirebaseAuthProvider').FirebaseAuthProvider;
  return <Provider>{children}</Provider>;
}
