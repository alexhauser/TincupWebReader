import { getLanguage } from './i18n'

/** Short date for lists: time for today, weekday for the last week, date otherwise. */
export function shortDate(ts: number): string {
  if (!ts) return ''
  const d = new Date(ts * 1000)
  const now = new Date()
  const lang = getLanguage()
  if (d.toDateString() === now.toDateString()) {
    return d.toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })
  }
  const diffDays = (now.getTime() - d.getTime()) / 86400000
  if (diffDays < 6 && diffDays > 0) {
    return d.toLocaleDateString(lang, { weekday: 'short' }) + ' ' + d.toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })
  }
  if (d.getFullYear() === now.getFullYear()) {
    return d.toLocaleDateString(lang, { day: 'numeric', month: 'short' })
  }
  return d.toLocaleDateString(lang, { day: 'numeric', month: 'short', year: 'numeric' })
}

export function longDate(ts: number): string {
  if (!ts) return ''
  return new Date(ts * 1000).toLocaleString(getLanguage(), { dateStyle: 'medium', timeStyle: 'short' })
}

export function relativeTime(ts: number | null): string {
  if (!ts) return ''
  const diff = Date.now() / 1000 - ts
  const rtf = new Intl.RelativeTimeFormat(getLanguage(), { numeric: 'auto' })
  if (Math.abs(diff) < 60) return rtf.format(-Math.round(diff), 'second')
  if (Math.abs(diff) < 3600) return rtf.format(-Math.round(diff / 60), 'minute')
  if (Math.abs(diff) < 86400) return rtf.format(-Math.round(diff / 3600), 'hour')
  return rtf.format(-Math.round(diff / 86400), 'day')
}

export function unreadBadge(n: number): string {
  return n > 999 ? '999+' : String(n)
}
