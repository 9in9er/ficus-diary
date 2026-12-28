export default function PlantPhoto(props) {
  if (process.env.REACT_APP_BACKEND === 'sql-local') {
    const SqlPlantPhoto = require('../sql/SqlPlantPhoto').default;
    return <SqlPlantPhoto {...props} />;
  }
  const FirebasePlantPhoto = require('./FirebasePlantPhoto').default;
  return <FirebasePlantPhoto {...props} />;
}
