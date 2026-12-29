/**
 * The file name a Content-Disposition header carries (RFC 6266: `filename*` before `filename`),
 * or the fallback when the header is missing or has no usable name. Path separators are
 * replaced, so the name can only ever be a file name.
 */
export function filenameFromContentDisposition(header: string | null | undefined, fallback: string): string {
  if (!header) return fallback

  let name = ''
  const encoded = /filename\*\s*=\s*[^']*'[^']*'([^;]+)/i.exec(header)
  if (encoded?.[1]) {
    try {
      name = decodeURIComponent(encoded[1].trim().replace(/^"|"$/g, ''))
    }
    catch {
      name = ''
    }
  }
  if (!name) {
    const plain = /filename\s*=\s*(?:"([^"]*)"|([^;]+))/i.exec(header)
    name = (plain?.[1] ?? plain?.[2] ?? '').trim()
  }

  name = name.replace(/[/\\]/g, '_')
  return name || fallback
}
