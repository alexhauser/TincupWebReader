export interface User {
  id: number
  email: string
  displayName: string
  isAdmin: boolean
  totpEnabled: boolean
}

export type Theme = 'system' | 'light' | 'dark'

export interface Prefs {
  theme: Theme
  language: 'auto' | 'en' | 'de'
  hideRead: boolean
  threadSort: 'date' | 'activity'
  textSize: number
  reflow: boolean
  preferHtml: boolean
  showImages: boolean
  monoFont: boolean
  navBarExpanded: boolean
  activeServerId: number | null
  activeGroupId: number | null
  collapsedServers: number[]
}

export interface SessionInfo {
  authenticated: boolean
  mfaPending?: boolean
  setupRequired?: boolean
  version: string
  build?: string | null
  user?: User
  prefs?: Prefs
  csrfToken?: string | null
}

export type Security = 'none' | 'tls' | 'starttls'

export interface Server {
  id: number
  name: string
  host: string
  port: number
  security: Security
  trustAllCerts: boolean
  username: string | null
  hasPassword: boolean
  fromName: string
  fromEmail: string
  signature: string | null
  color: string
  maxArticles: number
  syncEnabled: boolean
  syncInterval: number
  downloadBodies: boolean
  lastSyncAt: number | null
  lastSyncError: string | null
  groupsListedAt: number | null
}

export interface Group {
  id: number
  serverId: number
  name: string
  description: string | null
  moderated: boolean
  postingAllowed: boolean
  unread: number
  total: number
  lastSyncAt: number | null
}

export interface AvailableGroup {
  id: number
  name: string
  description: string | null
  moderated: boolean
  subscribed: boolean
  estimatedCount: number
}

export interface ThreadSummary {
  root: string
  rootPresent: boolean
  articleId: number
  subject: string
  fromName: string
  fromEmail: string
  date: number
  lastDate: number
  isRead: boolean
  total: number
  unread: number
}

export interface ThreadItem {
  id: number
  messageId: string
  subject: string
  fromName: string
  fromEmail: string
  date: number
  parent: string | null
  isRead: boolean
  hasAttachment: boolean
  depth: number
}

export interface Attachment {
  id: number
  filename: string
  contentType: string
  size: number
  isImage: boolean
  inline: boolean
}

export interface ArticleHeaders {
  subject: string
  fromName: string
  fromEmail: string
  date: number
  messageId: string
  newsgroups: string[]
  followupTo: string[]
  references: string[]
  replyTo: string | null
  organization: string | null
  userAgent: string | null
}

export interface Article {
  id: number
  serverId: number
  messageId: string
  root: string
  isRead: boolean
  parent: { id: number; fromName: string; date: number } | null
  groups: { id: number; name: string }[]
  headers: ArticleHeaders
  text: string
  html: string | null
  htmlOnly: boolean
  attachments: Attachment[]
}

export interface SearchResult {
  id: number
  subject: string
  fromName: string
  date: number
  root: string
  isRead: boolean
  groupId: number
  groupName: string
  snippet: string | null
}

export interface BodiesResult {
  done: boolean
  servers: {
    serverId: number
    done: boolean
    fetched: number
    gone: number
    remaining: number
    error: string | null
    locked?: boolean
  }[]
}

export interface SyncResult {
  done: boolean
  servers: {
    serverId: number
    done: boolean
    newArticles: number
    error: string | null
    locked?: boolean
    groups: { id: number; name: string; new: number; done: boolean; error: string | null }[]
  }[]
}
