// Older summaries count the last round. Thumbnails can be much older.
export function summaryPart(summary) {
  if (summary?.part) return summary.part;
  if (typeof summary?.drawn === 'number' || typeof summary?.sets === 'number') return 'covers';
  if (typeof summary?.filled === 'number') return 'data';
  return null;
}

// A partial progress update can still identify an unambiguous stage.
// Both parts can answer a chat message, so never guess from "chat".
export function progressPart(progress) {
  if (progress?.part) return progress.part;
  if (['brief', 'research', 'themes', 'planning', 'drawing'].includes(progress?.what)) return 'covers';
  if (progress?.what === 'filling') return 'data';
  return null;
}

// The same destination for the header, the history and the editor. A list
// row has a summary, whereas an open conversation has the complete view.
export function editPart(conversation) {
  if (conversation?.kind !== 'edit') return null;
  const { progress, view, summary } = conversation;
  return progressPart(progress) || view?.part || summaryPart(summary);
}

export function activityKind(conversation) {
  switch (editPart(conversation)) {
    case 'covers': return 'covers';
    case 'data': return conversation.bookIds.length > 1 ? 'batch' : 'metadata';
    default: return conversation.kind;
  }
}
