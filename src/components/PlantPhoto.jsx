export default function PlantPhoto(props) {
  if (process.env.REACT_APP_BACKEND === 'sql-local') return <div className={props.className} role='img' aria-label='Фотографии будут подключены на следующем этапе' style={{ aspectRatio: props.aspectRatio || '4 / 5', background: '#eee' }} />;
  const FirebasePlantPhoto = require('./FirebasePlantPhoto').default;
  return <FirebasePlantPhoto {...props} />;
}
