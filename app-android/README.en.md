# Snippet for Android

[Italiano](README.md)

The native app for your own [Snippet](../README.en.md): write, attach photos and voice
notes and reread the diary, even with no connection.

**Version 1.0.0, about 4 MB.** Read, write, record, search and edit, on phones and
tablets. The app is in Italian, like the site.

## Installing

1. The server needs Snippet 1.1.0 or later.
2. On the phone, download `Snippet-Android-1.0.0.apk` from the
   [releases](https://github.com/Indr1d-C0ld/Snippet/releases) and open it. Android asks
   once for permission to install from that source.
3. On the site, under “Accesso e sicurezza”, tap “Collega un telefono”: it gives you a
   single-use code to type into the app together with the address of your Snippet.

Updates install over the previous version: draft, pending entries and connection stay.

The correlation map, import and export stay on the site (“Altro” links to them), as do
adding or removing attachments on an existing entry and the words excluded from tags.

Kotlin and Jetpack Compose, Android 9 or later. No external services: the app talks only
to the address you give it, over HTTPS. No Firebase, no analytics, no ads.

![Today, the diary, an entry, writing](schermate/telefono.webp)

![Search, calendar, statistics](schermate/ritrovare.webp)

![Mood and place, the quick voice note, reminders](schermate/fuori.webp)

![On a tablet: the diary on the left, the open entry on the right](schermate/tablet.webp)

## What it does

- **Connecting** with a single-use code from the site, or with user and password, plus a
  recovery code if the second step is on.
- **Today**: what you wrote, the question of the day, memories, pinned entries.
- **Diary** to scroll through, with text and photos. Inside an entry: audio and video,
  documents, notes and related entries.
- **Search** by words, by meaning or both, with the same filters as the site (`tag:`,
  `persona:`, `da:`, `umore:`…) and the same saved searches.
- **Calendar** of the days you wrote on; from there you can read a day, a month, or the
  entries that are pinned, archived, with photos or with audio.
- **Tags, people, topics**: the entries of each and what they appear with. A tag can be
  renamed, merged or deleted; a person can be added, corrected or removed.
- **Editing** an entry, plus mood, place, tags, notes, pinning, archiving, deleting. The
  text in progress stays on the phone until you save it. If the entry changed elsewhere
  in the meantime, the app shows both versions and nothing is lost.
- **History** with differences and restore; a 30-day **trash**.
- **Statistics**: the year day by day, months, mood, places, hours, words.
- **Writing**: an optional title, text, voice notes, shots, photos and files, mood and
  place. The draft is saved as you type and survives the app being closed.
- **Recording with the screen off**, or with another app in front; you can finish from the
  notification too.
- **Quick voice note** from Quick Settings, the widget or a long press on the app icon:
  speak, tap “Fatto”, and it goes straight to the diary.
- **Place**: a name, new or already used. “Dove sono” adds the coordinates and recognises
  known places within 200 metres.
- **Share** from another app: text, links, photos and documents land in the draft.
- **Reminders**, off until you turn them on: one at the time you choose, with the question
  of the day, silent if you have already written; and memories of past months and years.
- **Writing offline.** The entry is stored on the phone first and then sent, even with the
  app closed. It keeps the date you saved it, and a repeated send creates no duplicates.
  If the server rejects it, the app says why and lets you fix it.
- **Reading offline**, if you turn it on: the last 90 days plus the entries you opened, or
  the whole diary. Calendar, tags and word search work too, on what is on the phone.
  Editing needs a connection.
- **Lock** with the phone's fingerprint, face or PIN.
- **Tablets and wide screens**: the list on the left and the entry on the right, also for
  tags, people, days and search results. Photos open full screen.
- **Accessibility**: controls named for TalkBack and at least 48 dp large, text contrast
  of at least 4.5:1 in both themes, system font sizes up to double. The squares of the year
  in the statistics are smaller: the same days open from the calendar.
- Light or dark theme, or the phone's own, with the site's colours and icons.

Photos picked with “Foto” and shots are reduced to 2560 px and lose the camera data,
location included. “File” sends everything as it is.

## What stays on the phone

| | |
|---|---|
| Unsent entries, draft and unsaved edits | encrypted, until they reach the diary |
| Copy of the diary | only if you turn it on; encrypted, with the attachments you opened (400 MB at most) |
| Device token | encrypted; the password is not kept |

Encryption is AES-256-GCM, with a key wrapped by the one in the Android Keystore, which
never leaves the phone. Only entry dates and numbers are in the clear. Everything is
excluded from backups. Once you leave the app, its preview among the recent ones is blank.

Three limits worth knowing:

- The lock closes the app, it does not add another layer of encryption: pending entries
  must be able to leave even with the app closed.
- A voice note is in the clear, in the app's private folder, while it is being recorded. A
  document opened with another app stays so until Snippet restarts.
- **Disconnecting from the app** deletes everything. **Disconnecting from the site** deletes
  the copy at the next contact with the server; unsent entries stay, and leave when you
  connect again.

## Permissions

Asked for only when needed; the app works even if you refuse them.

| | |
|---|---|
| Microphone | for voice notes |
| Precise location | only when you tap “Dove sono”, never in the background. It comes from Android, without Google services, and leaves only when you save the entry |
| Notifications | recording in progress, reminders, entries the diary did not accept |

Notifications and the widget never show the text of an entry. The quick voice note does
not ask to unlock Snippet: whoever holds the unlocked phone can add a voice note, not read
the diary. Reminders may be a few minutes late, or more if the phone has been idle for
hours: the app does not ask for the exact alarm permission.

## Building

You need JDK 21 and the Android SDK (platform 37, build-tools).

```bash
./gradlew testDebugUnitTest assembleDebug     # app/build/outputs/apk/debug/
```

For a signed build, create the key the first time, then compile:

```bash
./compila.sh --chiave        # in ~/.config/snippet-android: keep a copy
./compila.sh                 # dist/
```

With `SNIPPET_SERVER=https://…` in the `ambiente` file the address is already filled in at
first start. `./compila.sh --pubblica` makes a build with no address. The table of source
files is in the [Italian README](README.md#comè-fatta).

GPL-3.0 licence, like the rest of Snippet.
