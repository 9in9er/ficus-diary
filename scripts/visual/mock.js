export const useAuth = () => window.fixture.auth;
export const usePlants = () => window.fixture;
export default function mock(plant) {
  if (!plant) return { authMode: 'login', email: '', password: '' };
  return { src: plant.photo };
}
export const hasCareStatisticsCache = () => false;
export const loadCareStatistics = async () => [];
export const loadHistoryPage = async () => ({ items: [] });
export const executeBulkCare = () => {};
export const auth = {};
export const EmailAuthProvider = {};
export const reauthenticateWithCredential = () => {};
export const updatePassword = () => {};
