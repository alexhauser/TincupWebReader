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

  // Shaped like a real post whose newsreader writes hanging indents
  const hanging = [
    'Thanks for the logs, they were extremely instructive. And since all',
    'of you tested so quickly, I had time to reply before the podcast.',
    '',
    'Anna: You will likely see nearly a doubling in performance now',
    '      over the previous build. Your device supports clocking on',
    '      both edges of its clock. This build does that, too, now.',
    '',
    'Bob: With the logging build, please plug in your keyboard after',
    '     booting has settled down, and send me the resulting log.',
    '',
    '- First item of a list that is long enough to wrap around here so',
    '  and continues on an aligned line until it ends here.',
    '- Second item',
    '',
    '-- ',
    '/Me.  Upload a crash image: https://example.com/crashdump',
    '      https://example.com/register',
  ].join('\n')

  it('joins hanging indents without keeping the indentation', () => {
    const out = removeExcessLineBreaks(hanging).split('\n')
    expect(out[0]).toBe('Thanks for the logs, they were extremely instructive. And since all of you tested so quickly, I had time to reply before the podcast.')
    expect(out[2]).toBe('Anna: You will likely see nearly a doubling in performance now over the previous build. Your device supports clocking on both edges of its clock. This build does that, too, now.')
    expect(out[4]).toBe('Bob: With the logging build, please plug in your keyboard after booting has settled down, and send me the resulting log.')
    expect(out[6]).toBe('- First item of a list that is long enough to wrap around here so and continues on an aligned line until it ends here.')
    expect(out[7]).toBe('- Second item')
  })

  it('leaves the signature exactly as written', () => {
    const out = removeExcessLineBreaks(hanging)
    expect(out.endsWith('-- \n/Me.  Upload a crash image: https://example.com/crashdump\n      https://example.com/register')).toBe(true)
  })

  it('does not touch tables, ASCII art or indented code', () => {
    const msg = [
      'Here are the measurements from yesterday, as promised in the thread',
      'Name        Speed     Size     Result of the very long running test',
      'Drive A     120 MB/s  4 TB     passed without any errors at all here',
      'Drive B     95 MB/s   2 TB     failed after two hours of reading it',
      '',
      '+----------+---------+',
      '| Column a | Col b   |',
      '+----------+---------+',
      '',
      'To try it yourself, run the following small loop in your shell now',
      '    for f in *.log; do grep -c error "$f"; done',
      'and post the numbers you get, so that we can compare all of them.',
    ].join('\n')
    expect(removeExcessLineBreaks(msg)).toBe(msg)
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
