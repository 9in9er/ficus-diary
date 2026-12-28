import { fireEvent, render, screen, within } from '@testing-library/react';
import { SqlPhotoContext } from '../sql/SqlPlantPhoto';
import PlantPhoto from './PlantPhoto';
import PlantPhotoPreview from './PlantPhotoPreview';

const plant = { id: 'plant', name: 'Ficus', photoKey: 'key', photoGeneration: 7 };

test('the SQL thumbnail and full-size view request the same photo generation', async () => {
  const links = { read: jest.fn().mockResolvedValueOnce('/thumb').mockResolvedValueOnce('/original'), prioritize: jest.fn() };
  render(<SqlPhotoContext.Provider value={links}><PlantPhoto plant={plant} /></SqlPhotoContext.Provider>);
  expect(await screen.findByAltText(plant.name)).toHaveAttribute('src', '/thumb');
  expect(links.read).toHaveBeenCalledTimes(1);
  fireEvent.click(screen.getByRole('button'));
  const dialog = await screen.findByRole('dialog');
  expect(await within(dialog).findByAltText(plant.name)).toHaveAttribute('src', '/original');
  expect(links.read.mock.calls.map(([request]) => request)).toEqual([
    { plantId: plant.id, photoGeneration: 7, variant: 'thumbnail' },
    { plantId: plant.id, photoGeneration: 7, variant: 'original' },
  ]);
});

test('preview cancels a stale read when a new photo generation arrives', async () => {
  const links = { read: jest.fn().mockImplementationOnce(() => new Promise(() => {})).mockResolvedValue('/new'), prioritize: jest.fn() };
  const preview = generation => <SqlPhotoContext.Provider value={links}>
    <PlantPhotoPreview plant={{ ...plant, photoGeneration: generation }} />
  </SqlPhotoContext.Provider>;
  const { rerender } = render(preview(7));
  const signal = links.read.mock.calls[0][1];
  rerender(preview(8));
  expect(signal.aborted).toBe(true);
  expect(await screen.findByRole('img')).toHaveAttribute('src', '/new');
  expect(links.read.mock.calls[1][0]).toEqual({ plantId: plant.id, photoGeneration: 8, variant: 'thumbnail' });
});
