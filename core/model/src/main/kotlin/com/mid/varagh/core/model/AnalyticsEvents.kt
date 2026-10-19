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
    const val STORE_DOWNLOAD = "store_download"
    const val STORE_PURCHASE_STARTED = "store_purchase_started"

    const val ANNOTATION_SAVED = "annotation_saved"
    const val BOOK_COPY_EXPORTED = "book_copy_exported"

    const val LOGIN_STARTED = "login_started"
    const val LOGIN_SUCCEEDED = "login_succeeded"
    const val LOGIN_FAILED = "login_failed"
    const val LOGOUT = "logout"

    const val SETTING_CHANGED = "setting_changed"
}
