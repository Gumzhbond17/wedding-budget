/**
 * File name from a Content-Disposition header. Prefers the RFC 6266 / RFC 5987 `filename*`
 * (UTF-8, percent-encoded), which keeps Lao text, over the ASCII `filename` fallback.
 * Path separators are stripped, so a hostile header cannot name a file outside Downloads.
 * Returns null when the header is missing or names nothing usable.
 */
export function fileNameFromDisposition(header: string | null): string | null {
  if (!header) {
    return null
  }

  let name: string | null = null
  const extended = /filename\*\s*=\s*([\w-]+)'[^']*'([^;]+)/i.exec(header)

  if (extended && extended[1]!.toLowerCase() === 'utf-8') {
    try {
      name = decodeURIComponent(extended[2]!.trim())
    } catch {
      // Malformed percent-encoding: fall back to the plain parameter.
    }
  }

  if (name === null) {
    const plain = /filename\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;]+))/i.exec(header)
    name = plain ? (plain[1]?.replace(/\\(.)/g, '$1') ?? plain[2]!.trim()) : null
  }

  name = name?.replace(/[/\\]/g, '').trim() ?? ''

  return name === '' || name === '.' || name === '..' ? null : name
}

/**
 * Shows a PDF in a tab opened beforehand (window.open must run in the click itself, or popup
 * blockers stop it; the fetch happens after). The tab shows the browser's PDF viewer in a
 * frame under a bar with a Download button: a bare blob: URL would save under a random UUID
 * name, while the button saves under the API's file name.
 *
 * Built with DOM calls only, never HTML strings: the file name comes from a response header.
 * The object URL is not revoked: the viewer and the button read it as long as the tab is open,
 * and the browser frees it when this app's page unloads.
 */
export function previewPdf(preview: Window, blob: Blob, fileName: string, downloadLabel: string): void {
  const url = URL.createObjectURL(blob)
  const doc = preview.document
  doc.title = fileName

  const style = doc.createElement('style')
  style.textContent = 'html,body{margin:0;height:100%;font-family:system-ui,sans-serif}'
    + 'body{display:flex;flex-direction:column;background:#525659}'
    + 'header{display:flex;align-items:center;gap:12px;padding:8px 16px;background:#18181b;color:#fafafa}'
    + 'header span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px}'
    + 'a{padding:6px 14px;border-radius:6px;background:#22c55e;color:#052e16;font-weight:600;font-size:14px;text-decoration:none}'
    + 'iframe{flex:1;border:0;width:100%}'
  doc.head.append(style)

  const header = doc.createElement('header')
  const name = doc.createElement('span')
  name.textContent = fileName
  const link = doc.createElement('a')
  link.href = url
  link.download = fileName
  link.textContent = downloadLabel
  header.append(name, link)

  const frame = doc.createElement('iframe')
  frame.src = url
  frame.title = fileName

  doc.body.replaceChildren(header, frame)
}

/**
 * Hands a Blob to the browser as a download. The object URL is revoked on the next tick:
 * the click has started the download by then, and the Blob would otherwise stay in memory.
 */
export function saveBlob(blob: Blob, fileName: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = fileName
  link.rel = 'noopener'
  document.body.append(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}
