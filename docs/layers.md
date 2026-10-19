# Varagh: the three layers

## Layer 1: where books come from
1. **Your own PDFs** (unchanged): picked from the phone with the system file picker and read in place.
2. **The store** (remote builds only, `FeatureFlags.isStoreEnabled`): browse, search, filter by genre,
   author and format, open a book, get it (free or paid) and download it. Prices, orders and ownership
   always come from the server; the app never decides that something was paid.

## Layer 2: where books are kept and who may copy them
| | Personal book | Book downloaded from the store |
|---|---|---|
| File | wherever the reader keeps it (Storage Access Framework URI) | `files/purchased/*.vpdf`, encrypted (AES-256-CTR, per-file key wrapped by the Android Keystore) |
| Opened by | the reader, directly | the reader, through the app's own non-exported `ContentProvider` (`<package>.protected`) that decrypts into an unlinked temporary file |
| "Save a copy" to any folder | yes (book details, top bar) | **no**: refused in the UI, the use case and the file layer (`ProtectedContent`) |
| Cloud backup | library data only | excluded (`purchased`, `annotations`, `annotation_backups`) |
| Screenshots / screen recording while reading | allowed | blocked (`FLAG_SECURE`, removed when the reader closes) |
| Removed when | the reader removes it | the server stops confirming ownership (refund, revocation) |

Downloads made before encryption existed are encrypted once at the next start (`protectLegacyDownloads`),
and the plain file is deleted only after the encrypted copy decrypts to the same SHA-256.

What this cannot do: stop someone photographing the screen, or a rooted device with a debugger attached
to the running app. It stops copying the file, backups, `adb pull`, other apps and screenshots.

Readers can never upload a PDF to the server: only administrators can, through `/v1/admin/**`.

## Layer 3: PDF tools (reader)
The pencil button (bottom-right, hidden with the other controls) opens one compact toolbar:
highlight (4 colours), underline, pen, note, eraser, colour, undo, close. A single finger draws, two
fingers still pinch-zoom. A **Save** button appears only while there are unsaved changes, and leaving
with unsaved changes asks first.

| Saving | Personal book | Store download |
|---|---|---|
| Where | embedded into the PDF as standard annotations; the original file is **replaced** | the app's private storage (`files/annotations/<book>.json`), never in the book file |
| Safety | needs write access (granted once by picking the same file again); the original is backed up, the new file is verified (opens, same page count, SHA-256 read back) and the original is restored on any failure | n/a, the file is never touched |
| Visible elsewhere | yes, in any PDF viewer | no |

Not built yet: snapping highlights to real text (needs a text layer; PdfBox-Android can supply word
positions), search inside the book, and an in-app way to edit annotations already embedded in a personal
book's file (they are ordinary PDF annotations by then).
