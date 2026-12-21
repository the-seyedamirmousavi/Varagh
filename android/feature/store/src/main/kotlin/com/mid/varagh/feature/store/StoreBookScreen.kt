package com.mid.varagh.feature.store

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import androidx.compose.foundation.clickable
import com.mid.varagh.core.designsystem.component.CatalogSkeleton
import android.os.Build
import android.widget.Toast
import androidx.compose.ui.platform.LocalContext
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.animateContentSize
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.blur
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.bookPreviewModel
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.motion.AppearAnimated
import com.mid.varagh.core.designsystem.motion.VaraghMotion
import com.mid.varagh.core.designsystem.theme.BrandColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.StoreBookDetail
import java.util.Locale

// ---------------------------------------------------------------------------------------------
// Book screen: a hero in the colours of the cover, the languages to choose from, and one clear action.
// ---------------------------------------------------------------------------------------------

@Composable
fun StoreBookScreenRoute(
    onSuggestion: (String) -> Unit,
    onBack: () -> Unit,
    onOpenReader: (Long) -> Unit,
    onOpenBookDetails: (Long) -> Unit = {},
    onSignIn: () -> Unit,
    onGetGold: () -> Unit = onSignIn,
    onListen: (bookId: String, title: String, author: String?, coverUrl: String?) -> Unit = { _, _, _, _ -> },
    onReviewAuthor: (String) -> Unit = {},
    readersOfBook: (@Composable (String) -> Unit)? = null,
    viewModel: StoreBookViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    ObserveStorePreparations(viewModel, viewModel::watchPreparations)

    val context = LocalContext.current
    LaunchedEffect(viewModel, context) {
        viewModel.eventFlow.collect { event ->
            when (event) {
                is StoreBookEvent.OpenBookDetails -> onOpenBookDetails(event.localBookId)
                is StoreBookEvent.OpenReader -> onOpenReader(event.localBookId)
                is StoreBookEvent.PreparationNotice -> Toast.makeText(context, event.message, Toast.LENGTH_SHORT).show()
                is StoreBookEvent.OpenPayment -> {
                    val url = android.net.Uri.parse(event.url)
                    if (url.scheme == "https") {
                        context.startActivity(android.content.Intent(android.content.Intent.ACTION_VIEW, url))
                    }
                }
                StoreBookEvent.SignIn -> onSignIn()
                StoreBookEvent.GetGold -> onGetGold()
            }
        }
    }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.onResume() }

    StoreBookScreen(
        state = state,
        onBack = onBack,
        onRetry = viewModel::load,
        onLanguage = viewModel::onLanguageSelected,
        onPrimary = viewModel::onPrimaryAction,
        onReadingStatus = viewModel::openReadingStatus,
        onListen = { d -> onListen(d.id, d.title, d.author, d.coverUrl) },
        reviews = {
            state.detail?.let { book ->
                if (readersOfBook != null) {
                    readersOfBook(book.id)
                    Spacer(Modifier.height(VaraghSpacing.XLarge))
                }
            }
            BookReviewsSection(onSignIn = onSignIn, onAuthor = onReviewAuthor)
            BookShelf(
                stringResource(R.string.store_suggestions), state.suggestions, onSuggestion,
                loading = state.suggestionsLoading, keepVisible = true,
            )
            BookShelf(
                stringResource(R.string.store_author_books), state.authorBooks, onSuggestion,
                state.authorNextPage, viewModel::loadAuthorBooks,
            )
            BookShelf(
                stringResource(R.string.store_undiscovered), state.undiscovered, onSuggestion,
                state.undiscoveredNextPage, viewModel::loadUndiscovered,
            )
        },
    )
}

@Composable
internal fun BookShelf(
    title: String,
    books: List<com.mid.varagh.core.model.StoreBook>,
    onSuggestion: (String) -> Unit,
    nextPage: Int? = null,
    loadPage: (Int) -> Unit = {},
    loading: Boolean = false,
    keepVisible: Boolean = false,
) {
    if (books.isNotEmpty() || loading || keepVisible) {
        Spacer(Modifier.height(VaraghSpacing.XLarge))
        Text(title, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        LazyRow(
            contentPadding = PaddingValues(vertical = VaraghSpacing.Small),
            horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            if (loading && books.isEmpty()) items(6) {
                Spacer(
                    Modifier.width(116.dp).height(204.dp).clip(MaterialTheme.shapes.small)
                        .background(MaterialTheme.colorScheme.surfaceVariant),
                )
            }
            if (!loading && books.isEmpty()) item {
                Text(stringResource(R.string.store_suggestions_empty), style = MaterialTheme.typography.bodyMedium)
            }
            items(books, key = { it.id }) { book ->
                Column(
                    Modifier.width(116.dp).clip(MaterialTheme.shapes.small).clickable { onSuggestion(book.id) },
                    verticalArrangement = Arrangement.spacedBy(4.dp),
                ) {
                    RemoteCover(book.coverUrl, book.title, Modifier.fillMaxWidth())
                    Text(book.title, style = MaterialTheme.typography.titleSmall, minLines = 2, maxLines = 2, overflow = TextOverflow.Ellipsis)
                    book.author?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis) }
                    StoreAccessBadge(book.access)
                }
            }
            if (nextPage != null) item {
                LaunchedEffect(nextPage) { loadPage(nextPage) }
            }
        }
    }
}

@Composable
internal fun StoreBookScreen(
    state: StoreBookUiState,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onLanguage: (String) -> Unit,
    onPrimary: () -> Unit,
    onListen: (StoreBookDetail) -> Unit = {},
    /** «نظر خواننده‌ها» under the book (left out in previews and tests). */
    reviews: (@Composable () -> Unit)? = null,
    onReadingStatus: () -> Unit = {},
) {
    Box(
        Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background),
    ) {
        val detail = state.detail
        when {
            state.loading && detail == null -> CatalogSkeleton(Modifier.statusBarsPadding().padding(top = 56.dp), detail = true)
            detail == null && state.error is com.mid.varagh.core.domain.VaraghException.Network ->
                VaraghConnectionError(onRetry, Modifier.statusBarsPadding().padding(top = 56.dp))
            detail == null -> Box(Modifier.statusBarsPadding().padding(top = 56.dp)) {
                VaraghEmptyState(
                    icon = VaraghIcons.Offline,
                    title = stringResource(errorMessageRes(state.error)),
                    actionLabel = stringResource(com.mid.varagh.core.designsystem.R.string.common_retry),
                    onAction = onRetry,
                )
            }
            else -> Column(
                Modifier
                    .fillMaxSize()
                    .verticalScroll(rememberScrollState())
                    .testTag("store_book"),
            ) {
                Hero(detail, state)
                Column(
                    Modifier.padding(horizontal = VaraghSpacing.ScreenGutter),
                    verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XLarge),
                ) {
                    if (state.languages.isNotEmpty()) {
                        AppearAnimated(1) { LanguagePicker(state, onLanguage) }
                    }
                    AppearAnimated(2) {
                        Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                            ActionPanel(detail, state, onPrimary) { onListen(detail) }
                            val edition = state.selectedEdition
                            val downloaded = if (edition != null) state.isDownloaded(edition) else "" in state.downloaded
                            if (downloaded && state.canRead && state.preparationLanguage == null) {
                                TextButton(onClick = onReadingStatus) { Text(stringResource(R.string.store_reading_status)) }
                            }
                        }
                    }
                    (state.selectedEdition?.description ?: detail.description)?.takeIf { it.isNotBlank() }?.let { AppearAnimated(3) { About(it) } }
                    reviews?.let { AppearAnimated(4) { Column { it() } } }
                }
                Spacer(Modifier.navigationBarsPadding().height(VaraghSpacing.XXXLarge))
            }
        }
        BackButton(onBack)
    }
}

/** A round, slightly translucent back button over the hero. */
@Composable
private fun BackButton(onBack: () -> Unit) {
    Surface(
        shape = CircleShape,
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.72f),
        shadowElevation = 2.dp,
        modifier = Modifier
            .statusBarsPadding()
            .padding(VaraghSpacing.Medium)
            .size(44.dp),
    ) {
        IconButton(onClick = onBack) {
            Icon(VaraghIcons.Back, contentDescription = stringResource(R.string.store_back))
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Hero
// ---------------------------------------------------------------------------------------------

@Composable
private fun Hero(detail: StoreBookDetail, state: StoreBookUiState) {
    val edition = state.selectedEdition
    val title = edition?.title ?: detail.title
    val primaryCover = detail.coverFor(edition)
    val fallbackCover = detail.fallbackCoverUrl
    var useFallback by remember(primaryCover, fallbackCover) { mutableStateOf(false) }
    val cover = if (useFallback) fallbackCover else primaryCover
    val background = MaterialTheme.colorScheme.background
    Box(Modifier.fillMaxWidth()) {
        // The cover itself, blurred into a soft colour field behind everything (Android 12+ can blur; older
        // phones get a faint wash of the cover instead of a sharp copy).
        if (cover != null) {
            val blurs = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S
            AsyncImage(
                model = remember(cover) { bookPreviewModel(cover) },
                contentDescription = null,
                contentScale = ContentScale.Crop,
                modifier = Modifier
                    .matchParentSize()
                    .then(if (blurs) Modifier.blur(56.dp) else Modifier)
                    .graphicsLayer { alpha = if (blurs) 0.75f else 0.22f },
            )
        }
        Box(
            Modifier
                .matchParentSize()
                .background(
                    Brush.verticalGradient(
                        0f to background.copy(alpha = 0.10f),
                        0.55f to background.copy(alpha = 0.55f),
                        1f to background,
                    ),
                ),
        )
        Column(
            Modifier
                .fillMaxWidth()
                .statusBarsPadding()
                .padding(top = 64.dp, bottom = VaraghSpacing.XLarge, start = VaraghSpacing.XXLarge, end = VaraghSpacing.XXLarge),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            // The cover rises in gently the first time the page opens.
            val rise = remember { Animatable(0f) }
            LaunchedEffect(Unit) { rise.animateTo(1f, tween(VaraghMotion.ENTER_MS + 180)) }
            val shape = RoundedCornerShape(18.dp)
            RemoteCover(
                cover,
                title,
                Modifier
                    .width(176.dp)
                    .graphicsLayer {
                        alpha = rise.value
                        translationY = (1f - rise.value) * 36f
                        val s = 0.94f + 0.06f * rise.value
                        scaleX = s
                        scaleY = s
                    }
                    .clip(shape),
                downloading = state.busy is Busy.Downloading || state.preparing,
                onError = { if (primaryCover != fallbackCover) useFallback = true },
            )
            Spacer(Modifier.height(VaraghSpacing.XXLarge))
            Text(
                title,
                modifier = Modifier.testTag("store_hero_title"),
                style = MaterialTheme.typography.headlineSmall,
                fontWeight = FontWeight.Bold,
                textAlign = TextAlign.Center,
            )
            (edition?.author ?: detail.author)?.let {
                Text(
                    stringResource(R.string.store_by_author, it),
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.padding(top = VaraghSpacing.XSmall),
                )
            }
            Spacer(Modifier.height(VaraghSpacing.Large))
            val locale = currentLocale()
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small, Alignment.CenterHorizontally),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
            ) {
                (state.selectedEdition?.pageCount ?: detail.pageCount)?.let {
                    InfoPill(VaraghIcons.Pages, stringResource(R.string.store_pages, formatNumber(it.toLong(), locale)))
                }
                if (state.editions.size > 1) {
                    InfoPill(VaraghIcons.Language, stringResource(R.string.store_languages_count, formatNumber(state.editions.size.toLong(), locale)))
                }
                if (detail.hasAudiobook) InfoPill(VaraghIcons.Time, stringResource(R.string.store_has_audio))
                detail.categories.firstOrNull()?.let { InfoPill(null, it) }
            }
        }
    }
}

/** A small frosted pill: an icon and a fact about the book. */
@Composable
private fun InfoPill(icon: ImageVector?, text: String) {
    Surface(
        shape = RoundedCornerShape(50),
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.7f),
        border = BorderStroke(1.dp, Color.White.copy(alpha = 0.45f)),
    ) {
        Row(
            Modifier.padding(horizontal = VaraghSpacing.Medium, vertical = 6.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(6.dp),
        ) {
            icon?.let { Icon(it, contentDescription = null, modifier = Modifier.size(16.dp), tint = MaterialTheme.colorScheme.onSurfaceVariant) }
            Text(text, style = MaterialTheme.typography.labelLarge)
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Languages
// ---------------------------------------------------------------------------------------------

@Composable
private fun LanguagePicker(state: StoreBookUiState, onLanguage: (String) -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        Text(stringResource(R.string.store_language_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        LazyRow(
            horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            contentPadding = PaddingValues(vertical = VaraghSpacing.Small),
            modifier = Modifier.testTag("store_languages"),
        ) {
            items(state.languages, key = { it }) { code ->
                val edition = state.editions.firstOrNull { it.language == code }
                LanguageCard(
                    code = code,
                    edition = edition,
                    gold = state.accessForLanguage(code) == BookAccessLevel.GOLD,
                    selected = code == state.selectedLanguage,
                    inLibrary = edition != null && state.isDownloaded(edition),
                    preparationStatus = state.preparations[code]?.takeUnless { it == "READY" && edition != null },
                    onClick = { onLanguage(code) },
                )
            }
        }
    }
}

/** One language: its own name big, the name in the app's language small, and whether it is already on the phone. */
@Composable
private fun LanguageCard(
    code: String, edition: BookEdition?, gold: Boolean, selected: Boolean, inLibrary: Boolean, preparationStatus: String?, onClick: () -> Unit,
) {
    val ui = currentLocale()
    val green = Color(BrandColors.Green)
    val border by animateColorAsState(if (selected) green else MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.7f), label = "border")
    val container by animateColorAsState(
        if (selected) green.copy(alpha = 0.09f).compositeOver(MaterialTheme.colorScheme.surface) else MaterialTheme.colorScheme.surface,
        label = "container",
    )
    val scale by animateFloatAsState(if (selected) 1f else 0.96f, VaraghMotion.Bouncy, label = "scale")
    val native = languageName(code, inLanguageOf = null)
    val local = languageName(code, inLanguageOf = ui)
    Surface(
        onClick = onClick,
        shape = RoundedCornerShape(24.dp),
        color = container,
        border = BorderStroke(if (selected) 2.dp else 1.dp, border),
        shadowElevation = if (selected) 6.dp else 0.dp,
        modifier = Modifier
            .width(164.dp)
            .graphicsLayer {
                scaleX = scale
                scaleY = scale
            }
            .semantics {
                role = Role.RadioButton
                this.selected = selected
            }
            .testTag("language_$code"),
    ) {
        Column(Modifier.padding(VaraghSpacing.Large), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(native, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f), maxLines = 1)
                if (selected) {
                    Box(
                        Modifier
                            .size(22.dp)
                            .clip(CircleShape)
                            .background(green),
                        contentAlignment = Alignment.Center,
                    ) { Icon(VaraghIcons.Check, contentDescription = null, tint = Color.White, modifier = Modifier.size(14.dp)) }
                }
            }
            if (local != native) {
                Text(local, style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            Text(
                preparationStatus?.let { stringResource(preparationStatusLabel(it)) }
                    ?: edition?.title ?: stringResource(R.string.store_translation_option),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
            FlowRow(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                if (gold) StoreAccessBadge(BookAccessLevel.GOLD)
                if (edition?.original == true) Tag(stringResource(R.string.store_language_original), MaterialTheme.colorScheme.onSurfaceVariant)
                if (inLibrary) Tag(stringResource(R.string.store_language_in_library), green)
            }
            edition?.pageCount?.let {
                Text(
                    stringResource(R.string.store_pages, formatNumber(it.toLong(), ui)),
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }
}

@Composable
private fun Tag(text: String, color: Color) {
    Text(
        text,
        style = MaterialTheme.typography.labelSmall,
        color = color,
        modifier = Modifier
            .clip(RoundedCornerShape(50))
            .background(color.copy(alpha = 0.12f))
            .padding(horizontal = 8.dp, vertical = 2.dp),
    )
}

private fun Color.compositeOver(background: Color): Color {
    val a = alpha
    return Color(
        red = red * a + background.red * (1 - a),
        green = this.green * a + background.green * (1 - a),
        blue = blue * a + background.blue * (1 - a),
        alpha = 1f,
    )
}

/**
 * Name of a language: in its own language when [inLanguageOf] is null ("English", "العربية", "فارسی"),
 * otherwise in the given one ("انگلیسی"). Regions are kept ("português (Brasil)").
 */
internal fun languageName(code: String, inLanguageOf: Locale?): String {
    val locale = Locale.forLanguageTag(code)
    val display = inLanguageOf ?: locale
    val name = (if (locale.country.isNotEmpty()) locale.getDisplayName(display) else locale.getDisplayLanguage(display)).ifBlank { code }
    return name.replaceFirstChar { if (it.isLowerCase()) it.titlecase(display) else it.toString() }
}

// ---------------------------------------------------------------------------------------------
// Who may read it, and the one button
// ---------------------------------------------------------------------------------------------

@Composable
private fun ActionPanel(detail: StoreBookDetail, state: StoreBookUiState, onPrimary: () -> Unit, onListen: () -> Unit) {
    val ui = currentLocale()
    val edition = state.selectedEdition
    val language = edition?.takeIf { detail.isMultilingual }?.let { languageName(it.language, ui) }
    val inLibrary = if (edition != null) state.isDownloaded(edition) else "" in state.downloaded
    Surface(
        shape = RoundedCornerShape(28.dp),
        color = MaterialTheme.colorScheme.surface,
        shadowElevation = 3.dp,
    ) {
        Column(Modifier.padding(VaraghSpacing.XLarge), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                StoreAccessBadge(state.accessForLanguage(state.selectedLanguage), large = true)
                if (state.isGold && state.owned && state.goldMember) {
                    Text(stringResource(R.string.store_gold_member_note), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            if (state.selectedEarlyAccess) {
                Text(stringResource(R.string.store_translation_early_access),
                    style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            if ((state.goldLocked && !state.comingSoon) || state.preparationLanguage != null) {
                Text(stringResource(R.string.store_gold_only_title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
                Text(
                    stringResource(
                        when {
                            state.preparationLanguage != null -> R.string.store_translation_gold_access
                            state.signedIn -> R.string.store_gold_only_body
                            else -> R.string.store_gold_only_body_signed_out
                        },
                    ),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            val preparationLanguage = state.preparationLanguage
            val preparationStatus = state.selectedPreparationStatus
            val primaryLabel = preparationStatus?.let { stringResource(preparationStatusLabel(it)) } ?: when (val busy = state.busy) {
                is Busy.Downloading -> stringResource(R.string.store_downloading, busy.percent)
                Busy.Purchasing -> stringResource(R.string.store_opening_payment)
                Busy.RequestingPreparation -> stringResource(R.string.store_requesting_preparation)
                Busy.None -> when {
                    preparationLanguage != null && (!state.signedIn || !state.goldMember) ->
                        stringResource(R.string.store_translation_gold_only)
                    preparationLanguage != null ->
                        stringResource(R.string.store_prepare_in, languageName(preparationLanguage, ui))
                    state.canRead && inLibrary ->
                        stringResource(R.string.store_continue_reading)
                    state.canRead -> language?.let { stringResource(R.string.store_download_in, it) } ?: stringResource(R.string.store_read)
                    state.isPaid -> if (!state.signedIn) stringResource(R.string.store_sign_in_to_get) else
                        stringResource(R.string.store_buy_book, formatNumber((detail.price?.amount ?: 0L) / 10, ui))
                    state.comingSoon -> stringResource(R.string.store_coming_soon)
                    !state.signedIn && state.goldLocked -> stringResource(R.string.store_sign_in_for_gold)
                    !state.signedIn -> stringResource(R.string.store_sign_in_to_get)
                    state.goldLocked -> "👑  " + stringResource(R.string.store_get_gold)
                    else -> stringResource(R.string.store_read)
                }
            }
            (state.busy as? Busy.Downloading)?.let {
                val progress by animateFloatAsState(it.percent / 100f, tween(300), label = "download")
                LinearProgressIndicator(
                    progress = { progress },
                    color = MaterialTheme.colorScheme.primary,
                    trackColor = MaterialTheme.colorScheme.surfaceVariant,
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(8.dp)
                        .clip(RoundedCornerShape(50)),
                )
            }
            VaraghPrimaryButton(
                text = primaryLabel,
                onClick = onPrimary,
                enabled = preparationStatus == null && (state.busy == Busy.RequestingPreparation ||
                    (state.busy == Busy.None && (preparationLanguage != null || !state.comingSoon))),
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag("store_primary"),
            )
            state.preparations.forEach { (code, status) ->
                if (code != state.selectedLanguage && status != "READY") {
                    VaraghPrimaryButton(
                        text = "${languageName(code, ui)} · ${stringResource(preparationStatusLabel(status))}",
                        onClick = {},
                        enabled = false,
                        modifier = Modifier.fillMaxWidth(),
                    )
                }
            }
            // The audiobook: for whoever may read the book (anyone for a free one, no account needed).
            if (detail.hasAudiobook && (state.owned || (!detail.isGold && !state.isPaid))) {
                androidx.compose.material3.OutlinedButton(
                    onClick = onListen,
                    shape = RoundedCornerShape(50),
                    border = androidx.compose.foundation.BorderStroke(1.5.dp, MaterialTheme.colorScheme.primary),
                    contentPadding = PaddingValues(vertical = 14.dp),
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag("store_listen"),
                ) {
                    Icon(VaraghIcons.Headphones, contentDescription = null, tint = MaterialTheme.colorScheme.primary, modifier = Modifier.size(22.dp))
                    Spacer(Modifier.width(VaraghSpacing.Small))
                    Text(stringResource(R.string.store_listen), style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.onSurface)
                }
            }
            if (detail.isMultilingual && state.goldLocked && !state.comingSoon) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    Icon(VaraghIcons.Language, contentDescription = null, modifier = Modifier.size(18.dp), tint = Color(BrandColors.Green))
                    Text(stringResource(R.string.store_all_languages_gold), style = MaterialTheme.typography.bodyMedium)
                }
            }
            state.actionError?.let { Text(stringResource(actionErrorRes(it)), color = MaterialTheme.colorScheme.error) }
        }
    }
}

// ---------------------------------------------------------------------------------------------
// About
// ---------------------------------------------------------------------------------------------

@Composable
private fun About(description: String) {
    var expanded by rememberSaveable { mutableStateOf(false) }
    Column(Modifier.animateContentSize(), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        Text(stringResource(R.string.store_about_book), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(
            description,
            style = MaterialTheme.typography.bodyLarge,
            maxLines = if (expanded) Int.MAX_VALUE else COLLAPSED_LINES,
            overflow = TextOverflow.Ellipsis,
        )
        if (description.length > 240) {
            TextButton(onClick = { expanded = !expanded }, contentPadding = PaddingValues(0.dp)) {
                Text(stringResource(if (expanded) R.string.store_less else R.string.store_more), color = Color(BrandColors.Green))
            }
        }
    }
}

private const val COLLAPSED_LINES = 6
