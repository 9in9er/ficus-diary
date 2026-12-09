import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, Routes, Route } from 'react-router-dom';
import { onSnapshot } from 'firebase/firestore';
import { PlantsProvider, usePlants } from '../hooks/usePlants';
import PlantsNavigation from '../components/PlantsNavigation';
jest.mock('../firebase', () => ({ db: {} }));
jest.mock('../hooks/useAuth', () => ({ useAuth: () => ({ user: mockUser }) }));
jest.mock('firebase/firestore', () => ({ onSnapshot: jest.fn(), collection: jest.fn(), query: jest.fn(), where: jest.fn() }));
let mockUser, unsubscribe;
beforeEach(() => {
  mockUser = { uid: 'alice' }; unsubscribe = jest.fn(); onSnapshot.mockReset();
  onSnapshot.mockImplementation((_query, callback) => {
    callback({ docs: [{ id: `${mockUser.uid}-plant`, data: () => ({ name: `${mockUser.uid}-plant`, userId: mockUser.uid }) }] });
    return unsubscribe;
  });
});
function Consumer() {
  const { plants, care } = usePlants(mockUser);
  return <><PlantsNavigation dueCount={care.counts.attention} /><p>{plants.map(plant => plant.name).join(',')}</p></>;
}
function App() { return <MemoryRouter initialEntries={['/plants']}><PlantsProvider><Routes>
  <Route path='/plants' element={<Consumer />} /><Route path='/care' element={<Consumer />} />
</Routes></PlantsProvider></MemoryRouter>; }

test('one owner subscription is shared by consumers and remains mounted across navigation', () => {
  const view = render(<App />);
  expect(screen.getByText('alice-plant')).toBeInTheDocument(); expect(onSnapshot).toHaveBeenCalledTimes(1);
  fireEvent.click(screen.getByRole('link', { name: 'Уход' }));
  expect(screen.getByText('alice-plant')).toBeInTheDocument(); expect(onSnapshot).toHaveBeenCalledTimes(1);
  view.unmount(); expect(unsubscribe).toHaveBeenCalledTimes(1);
});

test('changing owner remounts the store and clears the previous owner data', () => {
  const view = render(<App />); mockUser = { uid: 'bob' }; view.rerender(<App />);
  expect(screen.queryByText('alice-plant')).not.toBeInTheDocument(); expect(screen.getByText('bob-plant')).toBeInTheDocument();
  expect(onSnapshot).toHaveBeenCalledTimes(2); expect(unsubscribe).toHaveBeenCalledTimes(1);
});
