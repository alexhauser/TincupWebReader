import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ThreadItem, ThreadSummary } from './types'

const get = vi.fn()
vi.mock('./api', () => ({
  api: { get: (...args: unknown[]) => get(...args), post: vi.fn(), put: vi.fn(), del: vi.fn() },
  ApiError: class extends Error {},
  setCsrfToken: vi.fn(),
  setUnauthenticatedHandler: vi.fn(),
}))

// i18n sets <html lang> on load; the tests run without a DOM
vi.stubGlobal('document', { documentElement: { lang: '' } })
const { store } = await import('./store.svelte')

function thread(root: string, unread: number): ThreadSummary {
  return {
    root, rootPresent: true, articleId: root.length, subject: root, fromName: '', fromEmail: '',
    date: 0, lastDate: 0, isRead: unread === 0, total: 2, unread,
  }
}

describe('hide read: fully read threads leave the list once the user leaves them', () => {
  beforeEach(() => {
    get.mockReset()
    store.prefs.hideRead = true
    store.setActiveThread(null)
    store.threadsGroupId = 1
    store.threads = [thread('a', 1), thread('b', 2), thread('c', 1)]
    store.threadsTotal = 3
  })

  it('keeps the active thread when it becomes fully read', () => {
    store.setActiveThread('b')
    store.threads[1].unread = 0
    store.pruneReadThreads()
    expect(store.threads.map((t) => t.root)).toEqual(['a', 'b', 'c'])
  })

  it('removes it when another thread becomes active, or when going back to the list', () => {
    store.setActiveThread('b')
    store.threads[1].unread = 0
    store.setActiveThread('c')
    expect(store.threads.map((t) => t.root)).toEqual(['a', 'c'])
    expect(store.threadsTotal).toBe(2)

    store.threads[1].unread = 0
    store.setActiveThread(null)
    expect(store.threads.map((t) => t.root)).toEqual(['a'])
  })

  it('with a delay, removes the left thread only later and marks it for the collapse animation', () => {
    vi.useFakeTimers()
    try {
      store.setActiveThread('b')
      store.threads[1].unread = 0
      store.setActiveThread('c', { delay: 800 })
      expect(store.threads.map((t) => t.root)).toEqual(['a', 'b', 'c'])
      vi.advanceTimersByTime(799)
      expect(store.threads).toHaveLength(3)
      vi.advanceTimersByTime(1)
      expect(store.threads.map((t) => t.root)).toEqual(['a', 'c'])
      expect([...store.pruningRoots]).toEqual(['b'])
    } finally {
      vi.useRealTimers()
    }
  })

  it('a pending delayed removal never removes the thread the user went back to', () => {
    vi.useFakeTimers()
    try {
      store.setActiveThread('b')
      store.threads[1].unread = 0
      store.setActiveThread('c', { delay: 800 })
      store.setActiveThread('b', { delay: 800 }) // clicked back into it before it was removed
      vi.advanceTimersByTime(1000)
      expect(store.threads.map((t) => t.root)).toEqual(['a', 'b', 'c'])
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps everything when read threads are shown', () => {
    store.prefs.hideRead = false
    store.setActiveThread('b')
    store.threads[1].unread = 0
    store.setActiveThread(null)
    expect(store.threads).toHaveLength(3)
  })

  it('keeps the active thread in place when a reload no longer returns it', async () => {
    store.setActiveThread('b')
    store.threads[1].unread = 0
    get.mockResolvedValue({ total: 2, threads: [thread('a', 1), thread('c', 1)] })
    await store.loadThreads(1)
    expect(store.threads.map((t) => t.root)).toEqual(['a', 'b', 'c'])

    store.setActiveThread(null)
    expect(store.threads.map((t) => t.root)).toEqual(['a', 'c'])
  })
})

describe('reloading the list refreshes the open thread tree', () => {
  const item = (id: number, isRead: boolean): ThreadItem => ({
    id, messageId: `<${id}>`, subject: '', fromName: '', fromEmail: '', date: 0, parent: null,
    isRead, hasAttachment: false, depth: 0,
  })

  beforeEach(() => {
    get.mockReset()
    store.prefs.hideRead = true
    store.setActiveThread(null)
    store.threadsGroupId = 1
    store.threadRoot = 'a'
    store.threadItems = [item(1, true), item(2, true)]
    store.threadUnreadIds = new Set([2]) // was unread when the thread was opened, read since
    store.threads = [{ ...thread('a', 0), total: 2 }]
  })

  afterEach(() => {
    store.threadRoot = null
    store.threadItems = []
  })

  it('reloads the tree when a new article arrived, keeping entries read since opening', async () => {
    get.mockImplementation(async (path: string) => path.endsWith('/threads')
      ? { total: 1, threads: [{ ...thread('a', 1), total: 3 }] }
      : [item(1, true), item(2, true), item(3, false)])
    await store.loadThreads(1)
    expect(store.threadItems.map((i) => i.id)).toEqual([1, 2, 3])
    expect([...store.threadUnreadIds].sort()).toEqual([2, 3])
  })

  it('leaves the tree alone when nothing changed', async () => {
    get.mockResolvedValue({ total: 1, threads: [{ ...thread('a', 0), total: 2 }] })
    await store.loadThreads(1)
    expect(get).toHaveBeenCalledTimes(1)
  })
})

describe('hide read: a single unread thread is expanded right away', () => {
  const load = async (total: number, threads: ThreadSummary[], groupId = 1) => {
    get.mockResolvedValue({ total, threads })
    await store.loadThreads(groupId)
  }

  beforeEach(() => {
    get.mockReset()
    store.prefs.hideRead = true
    store.setActiveThread(null)
    store.threadsGroupId = 1
    store.threads = []
    store.autoExpandRoot = null
  })

  it('picks the only thread if it has replies', async () => {
    await load(1, [thread('a', 1)])
    expect(store.autoExpandRoot).toBe('a')
  })

  it('not with several threads, a further page, a single article or read articles shown', async () => {
    await load(2, [thread('a', 1), thread('b', 1)])
    expect(store.autoExpandRoot).toBeNull()
    await load(2, [thread('a', 1)]) // only the first page was loaded
    expect(store.autoExpandRoot).toBeNull()
    await load(1, [{ ...thread('a', 1), total: 1 }])
    expect(store.autoExpandRoot).toBeNull()
    store.prefs.hideRead = false
    await load(1, [thread('a', 1)])
    expect(store.autoExpandRoot).toBeNull()
  })

  it('stays when a reload brings in a second thread, goes when the thread is gone or the group changes', async () => {
    await load(1, [thread('a', 1)])
    await load(2, [thread('a', 1), thread('b', 1)])
    expect(store.autoExpandRoot).toBe('a')
    await load(2, [thread('b', 1), thread('c', 1)]) // 'a' was read elsewhere
    expect(store.autoExpandRoot).toBeNull()

    await load(1, [thread('a', 1)])
    get.mockReturnValue(new Promise(() => {}))
    store.loadThreads(2)
    expect(store.autoExpandRoot).toBeNull()
  })
})
