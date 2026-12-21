package com.mid.varagh.core.model

/**
 * The names of the usage events the app reports (see backend-laravel README, "Usage analytics").
 * Names are lower-case snake case, at most 48 characters; they are stored and analysed server-side, so
 * renaming one splits its history: add new names instead.
 */
object AnalyticsEvents {
    /** Every launch of the app. props: first_open, app_version, os, device. */
    const val APP_OPEN = "app_open"

    /**
     * A failure the reader saw. props: where (store_list, store_book, store_download, reader_open...), kind (network,
     * server, rejected, forbidden, not_found, corrupt_download, invalid_file, other...), code (HTTP status), error_code.
     */
    const val APP_ERROR = "app_error"

    /**
     * The app crashed. Reported at the next start (a dying app cannot send anything). props: crashed_at (ms),
     * exception (class name), at (the app's own frame where it happened), screen (the last screen).
     */
    const val APP_CRASH = "app_crash"

    /** The feedback dialog was shown. props: trigger = periodic | settings. */
    const val FEEDBACK_SHOWN = "feedback_shown"

    /** The reader sent feedback. props: rating, category. */
    const val FEEDBACK_SENT = "feedback_sent"

    /** The reader closed the feedback dialog without sending. props: never (true when they asked not to be asked again). */
    const val FEEDBACK_DISMISSED = "feedback_dismissed"

    /**
     * The reader moved to a screen. [screen] carries its name. props: from (the screen they came from),
     * visit (how many times they have been on this screen since the app was opened),
     * prev_seconds (how long they stayed on the screen they left).
     */
    const val SCREEN_VIEW = "screen_view"

    /** A bottom-bar tab was tapped. props: tab, from, reselect (true when it was already the current tab). */
    const val TAB_SELECT = "tab_select"

    /** The app went to the background. props: foreground_seconds (how long it had been in front), last_screen. */
    const val APP_BACKGROUND = "app_background"

    /** The app came back to the front. props: background_seconds. */
    const val APP_FOREGROUND = "app_foreground"

    /** The store's search/filter panel was opened or closed by hand. props: open. */
    const val STORE_FILTERS_TOGGLE = "store_filters_toggle"

    /** A book was added to the library. props: title, author, pages, source = device | store. */
    const val BOOK_ADDED = "book_added"

    /** A book was opened in the reader. props: title, pages, source. */
    const val BOOK_OPENED = "book_opened"

    /** The reader closed a book. props: pages_read, seconds, started_at and ended_at (epoch ms). The server sums these per device and day. */
    const val READING_SESSION = "reading_session"

    const val STORE_SEARCH = "store_search"
    const val STORE_FILTER = "store_filter"
    const val STORE_BOOK_VIEW = "store_book_view"
    const val STORE_BANNER_OPENED = "store_banner_opened"
    const val PREMIUM_SHEET_OPENED = "premium_sheet_opened"
    const val PREMIUM_ACTIVATED = "premium_activated"
    const val PREMIUM_PURCHASE_STARTED = "premium_purchase_started"
    const val STORE_DOWNLOAD = "store_download"
    const val STORE_GET_GOLD = "store_get_gold"

    const val ANNOTATION_SAVED = "annotation_saved"
    const val BOOK_COPY_EXPORTED = "book_copy_exported"

    const val LOGIN_STARTED = "login_started"
    const val LOGIN_SUCCEEDED = "login_succeeded"
    const val LOGIN_FAILED = "login_failed"
    const val LOGOUT = "logout"

    const val SETTING_CHANGED = "setting_changed"

    /** The "make Varagh your PDF app" suggestion. props: trigger (reading | external | settings), status (varagh | none | other). */
    const val DEFAULT_PDF_PROMPT_SHOWN = "default_pdf_prompt_shown"
    const val DEFAULT_PDF_PROMPT_ACCEPTED = "default_pdf_prompt_accepted"
    const val DEFAULT_PDF_PROMPT_DISMISSED = "default_pdf_prompt_dismissed"
    const val DEFAULT_PDF_PROMPT_NEVER_ASK = "default_pdf_prompt_never_ask"
    const val DEFAULT_PDF_BECAME_DEFAULT = "default_pdf_became_default"

    /** Once per install: which app opened PDFs the first time the app looked. props: status, app. */
    const val DEFAULT_PDF_INITIAL_STATUS = "default_pdf_initial_status"

    /** A share card was shown / sent. props: type (reading | finished | streak | year), format (square | story), target (instagram | share | gallery). */
    /** The reader picked a language on a book with editions in several languages. props: language, book_id. */
    const val STORE_LANGUAGE_SELECTED = "store_language_selected"

    /** The audiobook player was opened. props: book_id, title. */
    const val AUDIO_OPENED = "audio_opened"

    const val SHARE_CARD_SHOWN = "share_card_shown"
    const val SHARE_CARD_SHARED = "share_card_shared"

    /** The year in review was opened / read to the last slide. props: year, source (library | history | debug). */
    const val YEAR_REVIEW_OPENED = "year_review_opened"
    const val YEAR_REVIEW_COMPLETED = "year_review_completed"
}
