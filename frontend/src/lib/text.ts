// Text processing for article bodies: re-flowing, quote structure, link detection, reply quoting.

/** Marker the backend inserts for inline (yEnc/uuencoded) attachments: U+FFFC followed by the id. */
export const ATTACHMENT_MARKER = '￼'

const URL_RE = /\b((?:https?|ftp):\/\/[^\s<>"'\])]+[^\s<>"'\]).,;:!?]|www\.[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:\/[^\s<>"'\])]*[^\s<>"'\]).,;:!?])?|mailto:[^\s<>"']+|news:[^\s<>"']+)/gi

export function containsLink(line: string): boolean {
  URL_RE.lastIndex = 0
  return URL_RE.test(line)
}

function getFirstWord(text: string): string {
  if (text.startsWith('\n')) return ''
  const t = text.trim()
  const m = /\s/.exec(t)
  return m ? t.substring(0, m.index) : t
}

function getLastWord(text: string): string {
  const t = text.trim()
  const i = t.search(/\s\S*$/)
  return i >= 0 ? t.substring(i + 1) : t
}

/**
 * Port of the Android app's "remove excess line breaks" heuristic: detects the wrap width of a
 * hard-wrapped message and joins lines that were wrapped by the sender's software.
 */
export function removeExcessLineBreaks(message: string): string {
  const lines = message.split('\n')
  if (lines.length < 2) return message

  let longest = 0
  for (const line of lines) {
    if (line.length > longest && !containsLink(line) && !line.trim().startsWith('>')) {
      longest = line.length
    }
  }
  if (longest < 30 || longest > 120) return message

  let result = ''
  for (let i = 0; i < lines.length; i++) {
    const line = lines[i]
    const isLast = i === lines.length - 1
    if (isLast) {
      result += line
      break
    }
    if (line === '') {
      result += '\n'
      continue
    }
    const lastWord = getLastWord(line)
    const lastChar = lastWord.length > 0 ? lastWord[lastWord.length - 1] : '.'
    const isEndOfSentence = '.:?!'.includes(lastChar)
    const next = lines[i + 1]
    const firstWordOfNext = next === '' ? '' : getFirstWord(next)
    const total = line.length + firstWordOfNext.length + (line.endsWith(' ') ? 0 : 1)
    const isQuote = line.trim().startsWith('>')
    if (total >= longest && !isEndOfSentence && firstWordOfNext !== '' && /\p{L}/u.test(line)
        && !firstWordOfNext.startsWith('>') && !isQuote && !line.startsWith('-- ')) {
      result += line + (line.endsWith(' ') ? '' : ' ')
    } else {
      result += line + '\n'
    }
  }
  return result
}

// ----------------------------------------------------------------------------- body structure

export type Segment = { kind: 'text'; text: string } | { kind: 'link'; text: string; href: string }

export type Block =
  | { kind: 'lines'; depth: number; lines: Segment[][]; signature: boolean }
  | { kind: 'attachment'; id: number }

/** Splits a line into text and link segments. */
export function linkify(line: string): Segment[] {
  const out: Segment[] = []
  let last = 0
  URL_RE.lastIndex = 0
  let m: RegExpExecArray | null
  while ((m = URL_RE.exec(line)) !== null) {
    if (m.index > last) out.push({ kind: 'text', text: line.substring(last, m.index) })
    const raw = m[0]
    const href = /^www\./i.test(raw) ? 'https://' + raw : raw
    if (/^(https?|ftp|mailto):/i.test(href)) {
      out.push({ kind: 'link', text: raw, href })
    } else {
      out.push({ kind: 'text', text: raw })
    }
    last = m.index + raw.length
  }
  if (last < line.length) out.push({ kind: 'text', text: line.substring(last) })
  if (out.length === 0) out.push({ kind: 'text', text: '' })
  return out
}

function quoteDepth(line: string): { depth: number; rest: string } {
  let depth = 0
  let rest = line
  for (;;) {
    const trimmed = rest.replace(/^\s+/, '')
    if (trimmed.startsWith('>')) {
      depth++
      rest = trimmed.substring(1)
    } else if (depth > 0 && /^\|(\s|$)/.test(trimmed)) {
      // "|" is also used as quote char by some clients - only after a ">"
      depth++
      rest = trimmed.substring(1)
    } else {
      break
    }
  }
  if (depth > 0 && rest.startsWith(' ')) rest = rest.substring(1)
  return { depth, rest }
}

/**
 * Parses a message body into blocks of equal quote depth. Blank lines inside a quote whose
 * neighbouring lines are quoted at the same depth are treated as part of the quote (the
 * Android app's "gap filling").
 */
export function parseBody(text: string): Block[] {
  const lines = text.replace(/\n+$/, '').split('\n')
  const blocks: Block[] = []
  let current: Extract<Block, { kind: 'lines' }> | null = null
  let inSignature = false

  const parsed = lines.map((l) => quoteDepth(l))
  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i]
    let { depth, rest } = parsed[i]

    const markerMatch = raw.match(/^￼(\d+)$/)
    if (markerMatch) {
      blocks.push({ kind: 'attachment', id: Number(markerMatch[1]) })
      current = null
      continue
    }

    if (depth === 0 && raw.trim() === '') {
      // Gap filling: empty line between two quoted lines of the same depth
      const prevDepth = current?.kind === 'lines' ? current.depth : 0
      const next = parsed[i + 1]
      if (prevDepth > 0 && next && next.depth > 0) depth = Math.min(prevDepth, next.depth)
    }
    if (depth === 0 && raw === '-- ') inSignature = true

    const signature = depth === 0 && inSignature
    if (!current || current.depth !== depth || current.signature !== signature) {
      current = { kind: 'lines', depth, lines: [], signature }
      blocks.push(current)
    }
    current.lines.push(linkify(depth === 0 ? raw : rest))
  }
  return blocks
}

// ----------------------------------------------------------------------------- reply

/** Strips the signature (everything after the last "-- " line). */
export function stripSignature(text: string): string {
  const lines = text.split('\n')
  const idx = lines.lastIndexOf('-- ')
  return idx >= 0 ? lines.slice(0, idx).join('\n') : text
}

/** Builds the quoted text for a reply. */
export function quoteForReply(text: string, attachmentNames: Map<number, string>): string {
  let body = stripSignature(text).replace(/\n+$/, '')
  body = body.replace(/^￼(\d+)$/gm, (_, id) => `<<attachment "${attachmentNames.get(Number(id)) ?? id}">>`)
  return body
    .split('\n')
    .map((l) => (l.startsWith('>') ? '>' + l : l === '' ? '>' : '> ' + l))
    .join('\n')
}

export function replySubject(subject: string): string {
  return /^re:/i.test(subject.trim()) ? subject.trim() : 'Re: ' + subject.trim()
}

// ----------------------------------------------------------------------------- formatting

export function formatSize(bytes: number): string {
  if (bytes < 1024) return bytes + ' B'
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB'
  return (bytes / 1024 / 1024).toFixed(1) + ' MB'
}
