import { useLayoutEffect, useRef, useState } from 'react';
import useAutoResizeTextarea from '../hooks/useAutoResizeTextarea';
import { formatDate } from '../utils/plantDates';
import pencil from '../i/icons/pencil.svg';

function NoteText({ text }) {
  const ref = useRef(null);
  const [expanded, setExpanded] = useState(false);
  const [overflow, setOverflow] = useState(false);
  useLayoutEffect(() => {
    const node = ref.current;
    const measure = () => setOverflow(node.scrollHeight > 3 * parseFloat(getComputedStyle(node).lineHeight) + 1);
    if (expanded) return;
    measure();
    if (!window.ResizeObserver) return;
    const observer = new ResizeObserver(measure);
    observer.observe(node);
    return () => observer.disconnect();
  }, [text, expanded]);
  return <>
    <div ref={ref} className={'notesText' + (overflow && !expanded ? ' notesText--preview' : '')}>{text}</div>
    {(overflow || expanded) && <button className='noteToggle' type='button' aria-expanded={expanded}
      onClick={() => setExpanded(!expanded)}>{expanded ? 'Свернуть' : 'Показать полностью'}</button>}
  </>;
}

export default function PlantNotes({ notes, total = notes.length, text = '', setText, onAdd, onDelete, onEdit,
  pending, locked, onExpand, timezone, children }) {
  const inputRef = useAutoResizeTextarea(text, false, !onAdd);
  const sorted = [...notes].sort((a, b) => new Date(b.createdAt) - new Date(a.createdAt));
  const renderNote = note => {
    const date = new Date(note.createdAt);
    const zone = /^\d{4}-\d{2}-\d{2}$/.test(note.createdAt) ? 'UTC' : timezone;
    return <li key={note.id} className='notesItem'>
      <div>
        <NoteText text={note.text} />
        <div className='notesDate'>
          {timezone ? date.toLocaleDateString('ru-RU', { timeZone: zone }) : formatDate(note.createdAt)}{' '}
          {date.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', timeZone: zone })}
        </div>
      </div>
      {onEdit && <button className='btn noteEdit' type='button' aria-label='Редактировать заметку'
        title='Редактировать заметку' disabled={pending || locked} onClick={() => onEdit(note)}>
        <img src={pencil} alt='' />
      </button>}
      {onDelete && <button className='btn btnDelete' type='button' aria-label='Удалить заметку'
        title='Удалить заметку' disabled={pending} onClick={() => onDelete(note)}>✖</button>}
    </li>;
  };
  return <div className='notesBlock'>
    {onAdd && <div className='notesAdd'>
      <textarea ref={inputRef} className='input notesInput' rows={1} aria-label='Новая заметка'
        placeholder='Новая заметка...' value={text} disabled={pending || locked} onChange={event => setText(event.target.value)} />
      <button className='btn btnSubmit' type='button' onClick={onAdd} disabled={pending} aria-label='Сохранить заметку'>↩</button>
    </div>}
    {!total && <p className='notesEmpty'>Пока нет заметок.</p>}
    {total > 0 && <ul className='notesList'>{sorted.slice(0, 3).map(renderNote)}</ul>}
    {total > 3 && <details className='notesMore' onToggle={event => onExpand?.(event.currentTarget.open)}>
      <summary>Показать все заметки ({total - 3})</summary>
      <ul className='notesList'>{sorted.slice(3).map(renderNote)}</ul>
    </details>}
    {children}
  </div>;
}
