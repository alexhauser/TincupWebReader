import { describe, expect, it } from 'vitest'
import { navMode } from './backstack'
import type { Route } from './router.svelte'

const group: Route = { name: 'group', groupId: 1 }
const thread: Route = { name: 'thread', groupId: 1, root: '<a@b>' }
const article: Route = { name: 'article', groupId: 1, articleId: 5 }

describe('navMode', () => {
  it('pushes screens opened from the thread list', () => {
    expect(navMode(group, thread)).toBe('push')
    expect(navMode(group, article)).toBe('push')
    expect(navMode(thread, article)).toBe('push')
  })

  it('moves between articles in place', () => {
    expect(navMode(article, { name: 'article', groupId: 1, articleId: 6 })).toBe('replace')
    expect(navMode(thread, { name: 'thread', groupId: 1, root: '<c@d>' })).toBe('replace')
  })

  it('returns to the root for newsgroups', () => {
    expect(navMode(group, { name: 'group', groupId: 2 })).toBe('root')
    expect(navMode(article, { name: 'group', groupId: 2 })).toBe('root')
    expect(navMode({ name: 'settings' }, group)).toBe('root')
    expect(navMode({ name: 'home' }, group)).toBe('root')
  })

  it('pushes pages and replaces a page by the same page', () => {
    expect(navMode(article, { name: 'compose', groupId: 1, replyTo: 5 })).toBe('push')
    expect(navMode(group, { name: 'settings' })).toBe('push')
    expect(navMode({ name: 'settings' }, { name: 'servers' })).toBe('push')
    expect(navMode({ name: 'servers' }, { name: 'server', id: 3 })).toBe('push')
    expect(navMode({ name: 'search', q: 'a' }, { name: 'search', q: 'b' })).toBe('replace')
  })
})
