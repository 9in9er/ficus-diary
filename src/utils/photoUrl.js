export function isHttpPhotoUrl(value) {
  if (typeof value !== 'string' || !/^https?:\/\//i.test(value.trim())) return false;
  try {
    const url = new URL(value.trim());
    return ['http:', 'https:'].includes(url.protocol) && !!url.hostname;
  } catch {
    return false;
  }
}

export function getDraftPhotoUrl(draft) {
  if (draft.photoSource !== 'url') return null;
  if (!isHttpPhotoUrl(draft.photoUrl)) {
    throw Object.assign(new Error('Введите корректную ссылку на изображение с http:// или https://.'), { photoError: true });
  }
  return draft.photoUrl.trim();
}

// Match the SQL external-photo contract before previewing a user-entered URL.
export function isHttpsPhotoUrl(value) {
  if (typeof value !== 'string' || value.length > 2048 || !/^https:\/\//i.test(value)
    || /[\s\p{C}\\]|%(?:0[0-9a-f]|1[0-9a-f]|7f)/iu.test(value)) return false;
  try {
    const url = new URL(value);
    const authority = /^https:\/\/([^/?#]+)/i.exec(value)?.[1];
    return !!authority && !authority.includes('@') && !!url.hostname && !url.username && !url.password;
  } catch { return false; }
}
