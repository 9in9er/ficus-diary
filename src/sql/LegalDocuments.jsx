import { Link, useParams } from 'react-router-dom';
import { documents } from './documentEditions';
import '../styles/LegalDocuments.scss';

export function DocumentLinks({ newTab = false }) {
  return <nav className='documentLinks' aria-label='Документы Ficus Diary'>
    {Object.entries(documents).map(([slug, doc]) =>
      <a key={slug} href={`/legal/${slug}/${doc.current}`} target={newTab ? '_blank' : undefined}
        rel='noopener noreferrer'>{doc.title}</a>)}
  </nav>;
}

export default function LegalDocument() {
  const { slug, version } = useParams();
  const doc = Object.hasOwn(documents, slug) && documents[slug];
  const edition = version ?? doc.current;
  const sections = doc && Object.hasOwn(doc.editions, edition) && doc.editions[edition];
  return <main className='legalDocument'>
    <Link to='/login'>← Ficus Diary</Link>
    {sections ? <article>
      <h1>{doc.title}</h1>
      <p className='edition'>Закрытая бета · Черновик · Версия {edition}</p>
      {sections.map(([heading, paragraph]) => <section key={heading}>
        <h2>{heading}</h2>
        <p>{paragraph}</p>
      </section>)}
    </article> : <h1>Документ или версия не найдены</h1>}
    <DocumentLinks />
  </main>;
}
