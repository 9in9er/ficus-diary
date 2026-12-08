Hey!

This app is for you and your plants. You can:

* add photo
* add watering
* add another notes
* sorted your plants and never don't forget watering

[Try it!](https://ficus-diary.ru/)

Production runs on REG.RU: a React/CRA frontend and a PHP 8.4 photo API.
Firebase Authentication and Firestore remain in the existing Firebase project.
Photos are stored privately outside the hosting document root.

GitHub Actions checks pull requests and automatically deploys successful pushes
to `main`. For a manual deployment, run **REG.RU checks and deployment** with
the `deploy` input enabled. Deployment credentials stay in the `regru` environment.

The Vercel project is retained with its old backend blocked and its Git connection
disconnected. Original Yandex Object Storage photos and private migration backups
are retained; production PHP does not use Yandex storage.

[Размещение на Рег.ру и однократный перенос фотографий](docs/regru-migration.md)
