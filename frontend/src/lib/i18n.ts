// Minimal i18n: English is the source language, German translations below.
// Usage: t('Mark all read') or t('{n} unread', { n: 5 })

const de: Record<string, string> = {
  // General
  'Cancel': 'Abbrechen',
  'Save': 'Speichern',
  'Delete': 'Löschen',
  'Close': 'Schließen',
  'Back': 'Zurück',
  'Press back again to exit.': 'Nochmal Zurück drücken zum Beenden.',
  'Yes': 'Ja',
  'No': 'Nein',
  'OK': 'OK',
  'Loading…': 'Lädt…',
  'Error': 'Fehler',
  'Retry': 'Erneut versuchen',
  'Saved.': 'Gespeichert.',
  'Copy': 'Kopieren',
  'Copied.': 'Kopiert.',
  'Never': 'Nie',
  'Load more': 'Mehr laden',
  'Refresh': 'Aktualisieren',
  'Search': 'Suche',
  'Settings': 'Einstellungen',
  'Log out': 'Abmelden',
  'Menu': 'Menü',
  'More': 'Mehr',

  // Login
  'Log in': 'Anmelden',
  'Setup': 'Einrichtung',
  'Setup token': 'Setup-Token',
  'Create the administrator account. You find the setup token in config.php.': 'Lege das Administratorkonto an. Das Setup-Token steht in der config.php.',
  'No account exists yet. Set setup_token in config.php to create the administrator account.': 'Es gibt noch kein Konto. Setze setup_token in der config.php, um das Administratorkonto anzulegen.',
  'Email': 'Email',
  'Password': 'Passwort',
  'Stay logged in on this device': 'Auf diesem Gerät angemeldet bleiben',
  'Two-factor authentication': 'Zwei-Faktor-Authentifizierung',
  'Enter the 6-digit code from your authenticator app, or one of your recovery codes.': 'Gib den 6-stelligen Code aus deiner Authenticator-App oder einen deiner Wiederherstellungscodes ein.',
  'Authentication code': 'Authentifizierungscode',
  'Verify': 'Bestätigen',
  'Accept invitation': 'Einladung annehmen',
  'Create your account': 'Konto erstellen',
  'Your name': 'Dein Name',
  'Create account': 'Konto erstellen',
  'This invitation link is invalid or has expired.': 'Dieser Einladungslink ist ungültig oder abgelaufen.',
  'At least 10 characters': 'Mindestens 10 Zeichen',
  'Repeat password': 'Passwort wiederholen',
  'The passwords do not match.': 'Die Passwörter stimmen nicht überein.',

  // Sidebar / groups
  'Subscribed newsgroups': 'Abonnierte Newsgroups',
  '(unread only)': '(nur ungelesene)',
  'Subscribe': 'Abonnieren',
  'Manage servers': 'Server verwalten',
  'Add server': 'Server hinzufügen',
  'Hide read': 'Gelesene ausblenden',
  'Show read': 'Gelesene anzeigen',
  'Mark all read': 'Alle als gelesen markieren',
  'No unread items available.': 'Keine ungelesenen Elemente verfügbar.',
  'No newsgroups found. Subscribe now!': 'Keine Newsgroups gefunden. Jetzt abonnieren!',
  'Pretty empty in here, isn\'t it?': 'Ziemlich leer hier, oder nicht?',
  'Time to add your first server!': 'Zeit, um den ersten Server hinzuzufügen!',
  'Syncing…': 'Synchronisiere…',
  'Last sync: {time}': 'Letzter Sync: {time}',
  'Sync failed: {error}': 'Sync fehlgeschlagen: {error}',
  '{n} new articles': '{n} neue Artikel',
  'Download message texts': 'Nachrichtentexte herunterladen',
  'Downloading message texts…': 'Lade Nachrichtentexte…',
  '{n} message texts downloaded, {m} remaining': '{n} Nachrichtentexte geladen, {m} verbleibend',
  '{n} message texts downloaded': '{n} Nachrichtentexte geladen',
  'Download stopped: {n} message texts downloaded, {m} remaining': 'Download gestoppt: {n} Nachrichtentexte geladen, {m} verbleibend',
  'Download failed: {error}': 'Download fehlgeschlagen: {error}',
  'Stop download': 'Download stoppen',
  'Stopping…': 'Stoppe…',
  'Really mark all newsgroups on "{name}" as read?': 'Wirklich alle Newsgroups auf "{name}" als gelesen markieren?',
  'Really mark all articles in "{name}" as read?': 'Wirklich alle Artikel in "{name}" als gelesen markieren?',
  'Really mark all articles in this thread as read?': 'Wirklich alle Artikel in diesem Thread als gelesen markieren?',
  'Number of unread items': 'Anzahl ungelesener Elemente',

  // Thread list
  'No articles found.': 'Keine Artikel gefunden.',
  'Select a newsgroup': 'Wähle eine Newsgroup',
  'Select an article': 'Wähle einen Artikel',
  'Mark read': 'Als gelesen markieren',
  'Mark as unread': 'Als ungelesen markieren',
  'Mark thread read': 'Thread als gelesen markieren',
  'Mark thread unread': 'Thread als ungelesen markieren',
  'Sort by thread start': 'Nach Thread-Beginn sortieren',
  'Sort by latest activity': 'Nach letzter Aktivität sortieren',
  'New post': 'Neuer Artikel',
  'Next unread': 'Nächster ungelesener',
  '{n} articles': '{n} Artikel',
  '{n} unread': '{n} ungelesen',
  'Thread': 'Thread',
  'Missing article': 'Fehlender Artikel',

  // Article view
  'Article': 'Artikel',
  'Reply': 'Antworten',
  'Previous': 'Zurück',
  'Next': 'Weiter',
  'In reply to {name} ({date})': 'Als Antwort auf {name} ({date})',
  'Remove excess line breaks': 'Überschüssige Zeilenumbrüche entfernen',
  'Show raw message': 'Quelltext anzeigen',
  'Hide raw message': 'Quelltext ausblenden',
  'Text size': 'Textgröße',
  'Fixed-width font': 'Schrift mit fester Breite',
  'Show HTML version': 'HTML-Version anzeigen',
  'Show text version': 'Textversion anzeigen',
  'Attachments': 'Anhänge',
  'Attachment': 'Anhang',
  'Download': 'Herunterladen',
  'Show headers': 'Kopfzeilen anzeigen',
  'Hide headers': 'Kopfzeilen ausblenden',
  'Newsgroups': 'Newsgroups',
  'Follow-up to': 'Followup-To',
  'Organization': 'Organisation',
  'Client': 'Client',
  'This article seems to have been removed or cancelled on the server.\n\nDelete the article header, or just mark it read?': 'Dieser Artikel scheint vom Server entfernt oder zurückgezogen worden zu sein.\n\nSoll die Artikelkopfzeile gelöscht, oder nur als gelesen markiert werden?',
  'Article not available': 'Artikel nicht verfügbar',
  'Reload from server': 'Neu vom Server laden',
  'The author requested replies by email.': 'Der Autor bittet um Antworten per Email.',
  'Reply by email': 'Per Email antworten',
  'Remote content is blocked.': 'Externe Inhalte sind blockiert.',

  // Compose
  'Compose': 'Verfassen',
  'To:': 'An:',
  'Subject': 'Betreff',
  'Send': 'Absenden',
  'Discard': 'Verwerfen',
  'Attach file': 'Datei anhängen',
  'Remove attachment': 'Anhang entfernen',
  'Referenced article:': 'Referenzierter Artikel:',
  'Remove reference to article': 'Referenz auf Artikel entfernen',
  'Preview': 'Vorschau',
  'Back to editing': 'Zurück zum Bearbeiten',
  'Preview: this is how your message will look.': 'Vorschau: So wird dein Artikel aussehen.',
  'On {date}, {name} wrote:': 'Am {date} schrieb {name}:',
  'Add newsgroup…': 'Newsgroup hinzufügen…',
  'This newsgroup is already selected.': 'Diese Newsgroup ist bereits ausgewählt.',
  'Your message has been posted.': 'Dein Artikel wurde gesendet.',
  'Posting failed: {error}': 'Posting fehlgeschlagen: {error}',
  'Discard this message?': 'Diese Nachricht verwerfen?',
  'Server': 'Server',
  'Draft restored.': 'Entwurf wiederhergestellt.',
  'Posting as {from}': 'Absender: {from}',
  'Set your name and email address in the server settings before posting.': 'Lege Name und Email-Adresse in den Server-Einstellungen fest, bevor du postest.',
  'moderated': 'moderiert',

  // Subscribe
  'Filter newsgroups…': 'Newsgroups filtern…',
  'Reload group list from server': 'Gruppenliste vom Server neu laden',
  'Loading the group list from the server. This can take a while on large servers…': 'Lade die Gruppenliste vom Server. Das kann bei großen Servern eine Weile dauern…',
  '{n} newsgroups': '{n} Newsgroups',
  'Add newsgroup by name': 'Newsgroup per Name hinzufügen',
  'Add': 'Hinzufügen',
  'Unsubscribing removes all cached articles of the group.': 'Beim Abbestellen werden alle zwischengespeicherten Artikel der Gruppe entfernt.',
  'Subscriptions saved.': 'Abonnements gespeichert.',

  // Servers
  'Edit server': 'Server bearbeiten',
  'Delete server': 'Server löschen',
  'Really delete the server "{name}"?': 'Den Server "{name}" wirklich löschen?',
  'Server settings': 'Server-Einstellungen',
  'Server name': 'Servername',
  'Host name or IP': 'Hostname oder IP',
  'Port': 'Port',
  'Connection security': 'Verbindungssicherheit',
  'None (plain text)': 'Keine (Klartext)',
  'TLS (usually port 563)': 'TLS (meist Port 563)',
  'STARTTLS (usually port 119)': 'STARTTLS (meist Port 119)',
  'Trust all certificates': 'Allen Zertifikaten vertrauen',
  'Authentication': 'Authentifizierung',
  'Some news servers require authentication to read or post articles.': 'Einige News-Server erfordern eine Authentifizierung, um Artikel zu lesen oder zu erstellen.',
  'Username': 'Benutzername',
  'Leave empty to keep the current password': 'Leer lassen, um das aktuelle Passwort zu behalten',
  'Identification': 'Identifikation',
  'Your name (for new posts)': 'Dein Name (für neue Postings)',
  'Your email address (for new posts)': 'Deine Email-Adresse (für neue Postings)',
  'Signature': 'Signatur',
  'Synchronization': 'Synchronisierung',
  'Fetch new articles for subscribed newsgroups in the background': 'Neue Artikel abonnierter Newsgroups im Hintergrund abrufen',
  'Sync interval': 'Sync-Intervall',
  'Max. number of articles for the first download': 'Max. Anzahl an Artikeln für erste Übertragung',
  '0 = unlimited': '0 = unbegrenzt',
  'Also download message texts in the background': 'Auch Nachrichtentexte im Hintergrund herunterladen',
  'Makes articles open without delay and lets the full-text search find them. Very large articles (binaries) are skipped.': 'Artikel öffnen sich ohne Verzögerung und die Volltextsuche findet sie. Sehr große Artikel (Binaries) werden übersprungen.',
  'Color': 'Farbe',
  'Test connection': 'Verbindung testen',
  'Connection successful.': 'Verbindung erfolgreich.',
  'Connection failed: {error}': 'Verbindung fehlgeschlagen: {error}',
  'The connection test failed. Save anyway?': 'Der Verbindungstest ist fehlgeschlagen. Trotzdem speichern?',
  '15 minutes': '15 Minuten',
  '30 minutes': '30 Minuten',
  '1 hour': '1 Stunde',
  '2 hours': '2 Stunden',
  '4 hours': '4 Stunden',
  '8 hours': '8 Stunden',
  '1 day': '1 Tag',
  'Posting not allowed on this server': 'Posten auf diesem Server nicht erlaubt',

  // Search
  'Search in:': 'Suchen in:',
  'All groups': 'Alle Gruppen',
  'Enter search term…': 'Suchbegriff eingeben…',
  'Subject + author only': 'Nur Betreff + Autor',
  'Subject + message text': 'Betreff + Nachrichtentext',
  '{n} results found.': '{n} Ergebnisse gefunden.',
  'Only downloaded message texts are searched.': 'Es werden nur bereits geladene Nachrichtentexte durchsucht.',

  // Settings
  'Appearance': 'Aussehen',
  'Theme': 'Theme',
  'System default': 'System-Standard',
  'Light': 'Hell',
  'Dark': 'Dunkel',
  'Language': 'Sprache',
  'Automatic': 'Automatisch',
  'Reading': 'Lesen',
  'Thread order': 'Thread-Reihenfolge',
  'Newest thread first': 'Neueste Threads zuerst',
  'Most recent activity first': 'Letzte Aktivität zuerst',
  'Prefer HTML version of messages': 'HTML-Version von Nachrichten bevorzugen',
  'Show image attachments inline': 'Bildanhänge direkt anzeigen',
  'Account': 'Konto',
  'Display name': 'Anzeigename',
  'Change password': 'Passwort ändern',
  'Current password': 'Aktuelles Passwort',
  'New password': 'Neues Passwort',
  'Password changed. All other sessions have been logged out.': 'Passwort geändert. Alle anderen Sitzungen wurden abgemeldet.',
  'Security': 'Sicherheit',
  'Two-factor authentication is enabled.': 'Zwei-Faktor-Authentifizierung ist aktiviert.',
  'Two-factor authentication is not enabled.': 'Zwei-Faktor-Authentifizierung ist nicht aktiviert.',
  'Enable two-factor authentication': 'Zwei-Faktor-Authentifizierung aktivieren',
  'Disable two-factor authentication': 'Zwei-Faktor-Authentifizierung deaktivieren',
  'Scan this QR code with your authenticator app (e.g. Aegis, Google Authenticator, 1Password), then enter the code shown in the app.': 'Scanne diesen QR-Code mit deiner Authenticator-App (z.B. Aegis, Google Authenticator, 1Password) und gib dann den angezeigten Code ein.',
  'Or enter this key manually:': 'Oder gib diesen Schlüssel manuell ein:',
  'Recovery codes': 'Wiederherstellungscodes',
  'Store these recovery codes in a safe place. Each code can be used once if you lose access to your authenticator app.': 'Bewahre diese Wiederherstellungscodes sicher auf. Jeder Code kann einmal verwendet werden, falls du keinen Zugriff auf deine Authenticator-App hast.',
  'Enter your password to disable two-factor authentication.': 'Gib dein Passwort ein, um die Zwei-Faktor-Authentifizierung zu deaktivieren.',
  'Active sessions': 'Aktive Sitzungen',
  'This device': 'Dieses Gerät',
  'Last active {time}': 'Zuletzt aktiv {time}',
  'Revoke': 'Widerrufen',
  'API tokens': 'API-Tokens',
  'API tokens allow other apps (such as the Tincup Android app) to access your account.': 'API-Tokens erlauben anderen Apps (z.B. der Tincup Android-App) den Zugriff auf dein Konto.',
  'Token name': 'Token-Name',
  'Create token': 'Token erstellen',
  'Copy this token now. It will not be shown again:': 'Kopiere dieses Token jetzt. Es wird nicht noch einmal angezeigt:',
  'A "Claude connector" token only allows read-only access to your newsgroups through the MCP endpoint, e.g. to let Claude summarize new articles.': 'Ein „Claude-Connector“-Token erlaubt nur lesenden Zugriff auf deine Newsgroups über den MCP-Endpunkt, z.B. damit Claude neue Artikel zusammenfassen kann.',
  'Connector URL:': 'Connector-URL:',
  'To add it to Claude Code, run:': 'Zum Hinzufügen in Claude Code ausführen:',
  'Copy command': 'Befehl kopieren',
  'Claude connector': 'Claude-Connector',
  'Access': 'Zugriff',
  'Full access': 'Voller Zugriff',
  'Claude connector (read-only)': 'Claude-Connector (nur lesen)',
  'Administration': 'Administration',
  'Users': 'Benutzer',
  'Invitations': 'Einladungen',
  'Create invitation': 'Einladung erstellen',
  'Email (optional)': 'Email (optional)',
  'Note (optional)': 'Notiz (optional)',
  'Send this link to the person you want to invite:': 'Sende diesen Link an die Person, die du einladen möchtest:',
  'used': 'verwendet',
  'expires {time}': 'läuft ab {time}',
  'expired': 'abgelaufen',
  'admin': 'Admin',
  'disabled': 'deaktiviert',
  'Disable': 'Deaktivieren',
  'Enable': 'Aktivieren',
  'Really delete this user and all their data?': 'Diesen Benutzer und alle seine Daten wirklich löschen?',
  'About': 'Über',
  'Keyboard shortcuts': 'Tastenkürzel',
  'Install app': 'App installieren',

  // Shortcuts
  'Next article': 'Nächster Artikel',
  'Previous article': 'Vorheriger Artikel',
  'Next unread article': 'Nächster ungelesener Artikel',
  'Scroll down / next unread': 'Nach unten blättern / nächster ungelesener',
  'Toggle read': 'Gelesen umschalten',
  'Compose new post': 'Neuen Artikel verfassen',
  'Focus search': 'Suche fokussieren',
  'Go back': 'Zurück',
  'Show this help': 'Diese Hilfe anzeigen',
}

// Messages produced by the backend (API errors, NNTP errors in sync and connection test results).
// The backend always answers in English; tServer() translates them. Keys with {placeholders} match
// messages with variable parts (server responses, names).
const deServer: Record<string, string> = {
  // Client-side (api.ts)
  'The server could not be reached.': 'Der Server ist nicht erreichbar.',
  'You are offline.': 'Du bist offline.',
  'Request failed ({status})': 'Anfrage fehlgeschlagen ({status})',

  // HTTP / auth
  'Please log in': 'Bitte melde dich an',
  'Login required': 'Anmeldung erforderlich',
  'Administrator privileges required': 'Administratorrechte erforderlich',
  'An internal error occurred': 'Ein interner Fehler ist aufgetreten',
  'Request body is not valid JSON': 'Der Request-Body ist kein gültiges JSON',
  'Method not allowed': 'Methode nicht erlaubt',
  'Not found': 'Nicht gefunden',
  'Invalid token': 'Ungültiges Token',
  'This API token may only be used for the MCP connector': 'Dieses API-Token darf nur für den MCP-Connector verwendet werden',
  'Unknown token scope': 'Unbekannter Token-Zugriff',
  'Setup has already been completed': 'Die Einrichtung wurde bereits abgeschlossen',
  'No such user': 'Benutzer nicht gefunden',
  'You cannot change your own account here': 'Du kannst dein eigenes Konto hier nicht ändern',
  'You cannot delete your own account': 'Du kannst dein eigenes Konto nicht löschen',
  'Please enter a valid email address': 'Bitte gib eine gültige Email-Adresse ein',
  'A user with this email address already exists': 'Es gibt bereits einen Benutzer mit dieser Email-Adresse',
  'The password must be at least {n} characters long': 'Das Passwort muss mindestens {n} Zeichen lang sein',
  'The current password is incorrect': 'Das aktuelle Passwort ist falsch',
  'The password is incorrect': 'Das Passwort ist falsch',
  'Invalid email address or password': 'Ungültige Email-Adresse oder falsches Passwort',
  'No pending two-factor login': 'Keine ausstehende Zwei-Faktor-Anmeldung',
  'Invalid authentication code': 'Ungültiger Authentifizierungscode',
  'Too many failed attempts. Please wait 15 minutes and try again.': 'Zu viele fehlgeschlagene Versuche. Bitte warte 15 Minuten und versuche es dann erneut.',
  'Invalid or missing CSRF token. Please reload the page.': 'Ungültiges oder fehlendes CSRF-Token. Bitte lade die Seite neu.',
  'Cross-origin request rejected': 'Ursprungsfremde Anfrage abgelehnt',
  'Invalid secret': 'Ungültiger Schlüssel',
  'The code is not valid. Check the time on your device and try again.': 'Der Code ist ungültig. Prüfe die Uhrzeit auf deinem Gerät und versuche es erneut.',
  'This invitation link is invalid or has expired': 'Dieser Einladungslink ist ungültig oder abgelaufen',

  // Articles, groups, posting, servers
  'Article not found': 'Artikel nicht gefunden',
  'The article is no longer available on the server (it may have expired or been cancelled).': 'Der Artikel ist auf dem Server nicht mehr verfügbar (er ist möglicherweise abgelaufen oder wurde zurückgezogen).',
  'Attachment not found': 'Anhang nicht gefunden',
  'Attachment "{name}" is too large or could not be uploaded': 'Der Anhang "{name}" ist zu groß oder konnte nicht hochgeladen werden',
  'Please enter at least 2 characters': 'Bitte gib mindestens 2 Zeichen ein',
  'Newsgroup not found': 'Newsgroup nicht gefunden',
  'Invalid newsgroup name': 'Ungültiger Newsgroup-Name',
  'Invalid newsgroup name: {name}': 'Ungültiger Newsgroup-Name: {name}',
  'The server does not carry this newsgroup': 'Der Server führt diese Newsgroup nicht',
  'Please select at least one newsgroup': 'Bitte wähle mindestens eine Newsgroup aus',
  'Please enter a subject': 'Bitte gib einen Betreff ein',
  'The message is empty': 'Die Nachricht ist leer',
  'Please set your name and email address in the server settings first': 'Bitte lege zuerst Name und Email-Adresse in den Server-Einstellungen fest',
  'The referenced article belongs to another server': 'Der referenzierte Artikel gehört zu einem anderen Server',
  'Server not found': 'Server nicht gefunden',
  'Please enter a valid host name': 'Bitte gib einen gültigen Hostnamen ein',
  'Invalid security mode': 'Ungültige Verbindungssicherheit',
  'Invalid port': 'Ungültiger Port',

  // NNTP client
  'Unable to connect to {host}: {detail}': 'Verbindung zu {host} nicht möglich: {detail}',
  'Server refused connection: {detail}': 'Der Server hat die Verbindung abgelehnt: {detail}',
  'STARTTLS not supported by server: {detail}': 'STARTTLS wird vom Server nicht unterstützt: {detail}',
  'TLS negotiation failed': 'TLS-Aushandlung fehlgeschlagen',
  'Authentication failed: {detail}': 'Authentifizierung fehlgeschlagen: {detail}',
  'Posting not allowed: {detail}': 'Posten nicht erlaubt: {detail}',
  'Posting failed: {detail}': 'Posting fehlgeschlagen: {detail}',
  'Connection lost while writing': 'Verbindung beim Senden verloren',
  'Timeout while reading from server': 'Zeitüberschreitung beim Lesen vom Server',
  'Connection closed by server': 'Verbindung vom Server geschlossen',
  'Invalid response from server: {detail}': 'Ungültige Antwort vom Server: {detail}',
  '{command} failed: {detail}': '{command} fehlgeschlagen: {detail}',
}

const dictionaries: Record<string, Record<string, string>> = { de }
const serverDictionaries: Record<string, Record<string, string>> = { de: deServer }

type Pattern = { re: RegExp; names: string[]; target: string }
const patternCache = new Map<string, Pattern[]>()

function serverPatterns(language: string): Pattern[] {
  let list = patternCache.get(language)
  if (list) return list
  list = []
  for (const [key, target] of Object.entries(serverDictionaries[language] ?? {})) {
    const names: string[] = []
    const parts = key.split(/\{(\w+)\}/)
    if (parts.length === 1) continue
    let re = '^'
    parts.forEach((p, i) => {
      if (i % 2) {
        names.push(p)
        re += '(.+?)'
      } else {
        re += p.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
      }
    })
    list.push({ re: new RegExp(re + '$', 's'), names, target })
  }
  patternCache.set(language, list)
  return list
}

/** Translates a message that came from the backend (or the API client); unknown messages are returned as is. */
export function tServer(message: string): string {
  const dict = serverDictionaries[lang]
  if (!dict || !message) return message
  if (dict[message]) return dict[message]
  for (const { re, names, target } of serverPatterns(lang)) {
    const m = re.exec(message)
    if (!m) continue
    let s = target
    names.forEach((n, i) => (s = s.replaceAll('{' + n + '}', m[i + 1])))
    return s
  }
  return message
}

let lang = 'en'

export function setLanguage(pref: 'auto' | 'en' | 'de' | string): void {
  if (pref === 'auto' || !pref) {
    lang = (navigator.languages?.[0] ?? navigator.language ?? 'en').toLowerCase().startsWith('de') ? 'de' : 'en'
  } else {
    lang = pref
  }
  document.documentElement.lang = lang
}

export function getLanguage(): string {
  return lang
}

export function t(key: string, params?: Record<string, string | number>): string {
  let s = dictionaries[lang]?.[key] ?? key
  if (params) {
    for (const [k, v] of Object.entries(params)) s = s.replaceAll('{' + k + '}', String(v))
  }
  return s
}

setLanguage('auto')
