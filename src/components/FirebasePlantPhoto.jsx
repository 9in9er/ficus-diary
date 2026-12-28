import usePlantPhoto from '../hooks/usePlantPhoto';
import PlantPhotoView from './PlantPhotoView';

export default function FirebasePlantPhoto(props) {
  return <PlantPhotoView {...props} usePhoto={usePlantPhoto} />;
}
