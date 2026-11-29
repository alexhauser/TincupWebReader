import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { beforeAll, describe, expect, it, vi } from 'vitest'

vi.stubGlobal('document', { documentElement: { lang: '' } })
vi.stubGlobal('navigator', { languages: ['en'], language: 'en' })

const { setLanguage, tServer } = await import('./i18n')

const backendSrc = fileURLToPath(new URL('../../../backend/src', import.meta.url))

function phpFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const p = join(dir, name)
    return statSync(p).isDirectory() ? phpFiles(p) : p.endsWith('.php') ? [p] : []
  })
}

describe('tServer', () => {
  beforeAll(() => setLanguage('de'))

  it('translates every literal HttpException message of the backend', () => {
    const missing: string[] = []
    for (const file of phpFiles(backendSrc)) {
      const src = readFileSync(file, 'utf8')
      for (const m of src.matchAll(/new HttpException\(\s*\d+\s*,\s*'[^']*'\s*,\s*'((?:[^'\\]|\\.)*)'\s*[,)]/g)) {
        const msg = m[1].replace(/\\'/g, "'")
        if (/^\w+ must be/.test(msg)) continue // developer-facing validation of API payloads
        if (tServer(msg) === msg) missing.push(msg)
      }
    }
    expect(missing).toEqual([])
  })

  it('translates messages with variable parts', () => {
    expect(tServer('Authentication failed: 481 Authentication rejected')).toBe('Authentifizierung fehlgeschlagen: 481 Authentication rejected')
    expect(tServer('GROUP de.test failed: 411 No such group')).toBe('GROUP de.test fehlgeschlagen: 411 No such group')
    expect(tServer('Attachment "a.png" is too large or could not be uploaded')).toBe('Der Anhang "a.png" ist zu groß oder konnte nicht hochgeladen werden')
    expect(tServer('Posting failed: 441 Posting rejected')).toBe('Posting fehlgeschlagen: 441 Posting rejected')
    expect(tServer('Invalid newsgroup name: x y')).toBe('Ungültiger Newsgroup-Name: x y')
    expect(tServer('The password must be at least 10 characters long')).toBe('Das Passwort muss mindestens 10 Zeichen lang sein')
    expect(tServer('Unable to connect to news.example.com:563: Connection refused')).toBe('Verbindung zu news.example.com:563 nicht möglich: Connection refused')
  })

  it('returns unknown messages unchanged and leaves English alone', () => {
    expect(tServer('Something unexpected')).toBe('Something unexpected')
    setLanguage('en')
    expect(tServer('Article not found')).toBe('Article not found')
    setLanguage('de')
  })
})
