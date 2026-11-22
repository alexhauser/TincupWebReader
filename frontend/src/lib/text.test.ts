import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { linkify, parseBody, quoteForReply, removeExcessLineBreaks, replySubject } from './text'

const fixture = (name: string) =>
  readFileSync(new URL('../../../backend/tests/fixtures/' + name, import.meta.url), 'latin1').replace(/\r\n/g, '\n')

describe('removeExcessLineBreaks', () => {
  it('joins hard wrapped lines like the Android app', () => {
    const input = fixture('folded_message.txt')
    const out = removeExcessLineBreaks(input)
    const expected = fixture('unfolded_message.txt')
    // Same paragraphs; compare without trailing whitespace differences
    const norm = (s: string) => s.split('\n').map((l) => l.trimEnd()).join('\n').trim()
    expect(norm(out)).toBe(norm(expected))
  })

  it('leaves short messages alone', () => {
    expect(removeExcessLineBreaks('a\nb')).toBe('a\nb')
  })
})

describe('parseBody', () => {
  it('groups quotes by depth and fills gaps', () => {
    const blocks = parseBody('Hi\n> quoted\n\n> still quoted\n>> deeper\nanswer\n-- \nsig')
    const kinds = blocks.map((b) => (b.kind === 'lines' ? `${b.depth}${b.signature ? 's' : ''}:${b.lines.length}` : 'att'))
    expect(kinds).toEqual(['0:1', '1:3', '2:1', '0:1', '0s:2'])
  })

  it('extracts attachment markers', () => {
    const blocks = parseBody('text\n￼3\nmore')
    expect(blocks[1]).toEqual({ kind: 'attachment', id: 3 })
  })
})

describe('linkify', () => {
  it('finds urls without trailing punctuation', () => {
    const segs = linkify('See https://example.com/a?b=1. And www.test.de, ok')
    expect(segs.filter((s) => s.kind === 'link').map((s) => (s as any).href)).toEqual([
      'https://example.com/a?b=1',
      'https://www.test.de',
    ])
  })
  it('does not linkify javascript urls', () => {
    expect(linkify('javascript:alert(1)').every((s) => s.kind === 'text')).toBe(true)
  })
})

describe('reply helpers', () => {
  it('quotes and strips signature', () => {
    expect(quoteForReply('Hello\n> old\n\nBye\n-- \nsig\n', new Map())).toBe('> Hello\n>> old\n>\n> Bye')
  })
  it('prefixes subject once', () => {
    expect(replySubject('Re: x')).toBe('Re: x')
    expect(replySubject('x')).toBe('Re: x')
  })
})
