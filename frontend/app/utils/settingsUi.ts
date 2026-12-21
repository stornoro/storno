/** Table look shared by every list in Settings. Pass as `:ui` to `UTable`. */
export const settingsTableUi = {
  base: 'table-fixed',
  thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
  tbody: '[&>tr]:last:[&>td]:border-b-0',
  th: 'px-4 text-xs font-semibold text-muted',
  td: 'px-4 border-b border-default',
}
