package com.mid.varagh.feature.profile

import androidx.annotation.StringRes
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.draw.scale
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.rememberDateFormatter
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.GoldColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumPlan
import com.mid.varagh.core.model.PremiumStatus
import java.text.NumberFormat
import java.util.Locale
import kotlin.math.cos
import kotlin.math.sin
import kotlin.random.Random

/**
 * The profile card of a gold member: charcoal with a gold edge and a slow shine, light text and gold accents. The
 * card's own content (avatar, name, stats) is drawn inside with the colours switched, so it stays one card.
 */
@Composable
internal fun GoldProfileCard(animate: Boolean, modifier: Modifier = Modifier, content: @Composable ColumnScope.() -> Unit) {
    val shine = if (animate) {
        rememberInfiniteTransition(label = "shine").animateFloat(
            initialValue = -0.6f, targetValue = 1.6f,
            animationSpec = infiniteRepeatable(tween(3_800, delayMillis = 1_600, easing = LinearEasing), RepeatMode.Restart), label = "shine",
        ).value
    } else {
        -1f
    }
    val shape = RoundedCornerShape(28.dp)
    val colors = MaterialTheme.colorScheme.copy(
        primary = GoldColors.Gold, onPrimary = GoldColors.Night, onSurface = Color.White,
        onSurfaceVariant = Color.White.copy(alpha = 0.68f), surfaceVariant = Color(0xFF3A3328),
    )
    Column(
        modifier
            .fillMaxWidth()
            .clip(shape)
            .background(Brush.linearGradient(listOf(GoldColors.NightSoft, GoldColors.Night, GoldColors.Night)))
            .border(1.dp, Brush.linearGradient(listOf(GoldColors.GoldLight, GoldColors.GoldDeep.copy(alpha = 0.4f), GoldColors.Gold)), shape)
            .drawWithContent {
                drawContent()
                if (shine > -1f) { // a soft band of light passing over the card now and then
                    val x = size.width * shine
                    drawRect(
                        Brush.linearGradient(
                            listOf(Color.Transparent, GoldColors.GoldLight.copy(alpha = 0.13f), Color.Transparent),
                            start = Offset(x - size.width * 0.3f, 0f), end = Offset(x + size.width * 0.3f, size.height),
                        ),
                    )
                }
            }
            .padding(VaraghSpacing.CardPadding)
            .testTag("gold_profile_card"),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        MaterialTheme(colorScheme = colors, typography = MaterialTheme.typography, shapes = MaterialTheme.shapes) {
            CompositionLocalProvider(LocalContentColor provides Color.White) { content() }
        }
    }
}

/** A gold ring around the avatar and a medal on it, for members; the avatar as it is for everyone else. */
@Composable
internal fun GoldAvatarFrame(active: Boolean, modifier: Modifier = Modifier, content: @Composable BoxScope.() -> Unit) {
    if (!active) {
        Box(modifier, content = content)
        return
    }
    Box(modifier.testTag("gold_avatar_ring"), contentAlignment = Alignment.TopCenter) {
        Box(
            Modifier
                .fillMaxSize()
                .border(3.dp, GoldColors.ring, CircleShape)
                .padding(6.dp),
            content = content,
        )
        Box(
            Modifier
                .offset(y = (-10).dp)
                .size(30.dp)
                .clip(CircleShape)
                .background(GoldColors.gold),
            contentAlignment = Alignment.Center,
        ) {
            Icon(VaraghIcons.Premium, contentDescription = null, tint = GoldColors.Night, modifier = Modifier.size(18.dp))
        }
    }
}

/** The gold "عضو طلایی" pill under a member's name. */
@Composable
internal fun GoldPill(modifier: Modifier = Modifier) {
    Row(
        modifier
            .clip(RoundedCornerShape(50))
            .background(GoldColors.gold)
            .padding(horizontal = 12.dp, vertical = 4.dp)
            .testTag("gold_pill"),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(4.dp),
    ) {
        Icon(VaraghIcons.Premium, contentDescription = null, tint = GoldColors.Night, modifier = Modifier.size(15.dp))
        Text(stringResource(R.string.gold_pill), style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold, color = GoldColors.Night)
    }
}

/** The bottom of a member's card: what the membership gives, since when, and until when. */
@Composable
internal fun GoldMembershipStrip(status: PremiumStatus, now: Long, modifier: Modifier = Modifier) {
    val dates = rememberDateFormatter()
    val locale = currentLocale()
    Column(modifier.fillMaxWidth().testTag("gold_membership"), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        Box(Modifier.fillMaxWidth().height(1.dp).background(GoldColors.Gold.copy(alpha = 0.3f)))
        Text(
            stringResource(R.string.gold_member_perk),
            style = MaterialTheme.typography.bodyMedium,
            color = GoldColors.GoldLight,
            textAlign = TextAlign.Center,
            modifier = Modifier.fillMaxWidth(),
        )
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
            status.since?.let { MemberFact(R.string.gold_member_since, dates.date(it)) }
            val left = status.daysLeft(now)
            when {
                status.lifetime -> MemberFact(R.string.gold_member_until, stringResource(R.string.gold_lifetime), alignEnd = true)
                left != null -> MemberFact(R.string.gold_member_until, stringResource(R.string.gold_days_left, formatNumber(left.toLong(), locale)), alignEnd = true)
            }
        }
    }
}

@Composable
private fun MemberFact(@StringRes label: Int, value: String, alignEnd: Boolean = false) {
    Column(horizontalAlignment = if (alignEnd) Alignment.End else Alignment.Start) {
        Text(stringResource(label), style = MaterialTheme.typography.labelMedium, color = Color.White.copy(alpha = 0.6f))
        Text(value, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, color = Color.White)
    }
}

/** For readers who are not members, where the offer is open: a gold button at the foot of the profile card. */
@Composable
internal fun GoldJoinButton(onClick: () -> Unit, modifier: Modifier = Modifier) {
    Row(
        modifier
            .fillMaxWidth()
            .padding(top = VaraghSpacing.Medium)
            .clip(RoundedCornerShape(18.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
            .border(1.dp, MaterialTheme.colorScheme.outlineVariant, RoundedCornerShape(18.dp))
            .clickable(role = Role.Button, onClick = onClick)
            .padding(horizontal = VaraghSpacing.Large, vertical = VaraghSpacing.Medium)
            .testTag("gold_join"),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Box(Modifier.size(36.dp).clip(CircleShape).background(GoldColors.gold), contentAlignment = Alignment.Center) {
            Icon(VaraghIcons.Premium, contentDescription = null, tint = GoldColors.Night, modifier = Modifier.size(20.dp))
        }
        Column(Modifier.weight(1f)) {
            Text(stringResource(R.string.gold_join_title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            Text(stringResource(R.string.gold_join_subtitle), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Icon(VaraghIcons.Chevron, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.size(20.dp))
    }
}

/** Choosing a plan and how to pay: by bank card (rials) or in crypto (dollars, when the plan has a dollar price). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun GoldPurchaseSheet(offer: PremiumOffer?, busy: Boolean, onBuy: (PremiumPlan, PaymentMethod) -> Unit, onDismiss: () -> Unit) {
    val plans = offer?.plans.orEmpty()
    var selected by rememberSaveable { mutableStateOf((plans.firstOrNull { it.recommended } ?: plans.firstOrNull())?.id) }
    val plan = plans.firstOrNull { it.id == selected } ?: plans.firstOrNull()
    val locale = currentLocale()
    val methods = offer?.methods.orEmpty()
    ModalBottomSheet(onDismissRequest = onDismiss, sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)) {
        Column(
            Modifier.navigationBarsPadding().verticalScroll(rememberScrollState()).padding(horizontal = VaraghSpacing.ScreenGutter).padding(bottom = VaraghSpacing.Large).testTag("gold_sheet"),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
                Box(Modifier.size(44.dp).clip(CircleShape).background(GoldColors.gold), contentAlignment = Alignment.Center) {
                    Icon(VaraghIcons.Premium, contentDescription = null, tint = GoldColors.Night, modifier = Modifier.size(26.dp))
                }
                Column {
                    Text(stringResource(R.string.gold_join_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                    Text(stringResource(R.string.gold_join_subtitle), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                listOf(R.string.gold_perk_books, R.string.gold_perk_badge, R.string.gold_perk_support).forEach {
                    Text("✦  " + stringResource(it), style = MaterialTheme.typography.bodyLarge)
                }
            }
            if (plans.isEmpty() || methods.isEmpty()) {
                Text(
                    stringResource(R.string.gold_purchase_soon),
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.testTag("gold_soon"),
                )
                return@Column
            }
            plans.forEach { p -> PlanOption(p, p.id == plan?.id, locale) { selected = p.id } }
            if (plan != null && PaymentMethod.CARD in methods) {
                Button(
                    onClick = { onBuy(plan, PaymentMethod.CARD) },
                    enabled = !busy,
                    colors = ButtonDefaults.buttonColors(containerColor = GoldColors.Night, contentColor = GoldColors.GoldLight),
                    modifier = Modifier.fillMaxWidth().height(52.dp).testTag("gold_pay_card"),
                ) { Text(stringResource(R.string.gold_pay_card, toman(plan.price.amount, locale)), fontWeight = FontWeight.Bold) }
            }
            if (plan?.priceUsd != null && PaymentMethod.CRYPTO in methods) {
                OutlinedButton(
                    onClick = { onBuy(plan, PaymentMethod.CRYPTO) },
                    enabled = !busy,
                    modifier = Modifier.fillMaxWidth().height(52.dp).testTag("gold_pay_crypto"),
                ) { Text(stringResource(R.string.gold_pay_crypto, dollars(plan.priceUsd!!.amount, locale))) }
            }
            Text(stringResource(R.string.gold_purchase_note), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@Composable
private fun PlanOption(plan: PremiumPlan, selected: Boolean, locale: Locale, onClick: () -> Unit) {
    val shape = RoundedCornerShape(18.dp)
    Row(
        Modifier
            .fillMaxWidth()
            .clip(shape)
            .border(if (selected) 2.dp else 1.dp, if (selected) GoldColors.Gold else MaterialTheme.colorScheme.outlineVariant, shape)
            .background(if (selected) GoldColors.Gold.copy(alpha = 0.10f) else Color.Transparent)
            .clickable(role = Role.RadioButton, onClick = onClick)
            .padding(horizontal = VaraghSpacing.Large, vertical = VaraghSpacing.Medium)
            .testTag("gold_plan_${plan.id}"),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(Modifier.weight(1f)) {
            Text(plan.name, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            Text(
                plan.days?.let { stringResource(R.string.gold_plan_days, formatNumber(it.toLong(), locale)) } ?: stringResource(R.string.gold_lifetime),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            // renewing in time keeps the price this member paid before: what the gateway will ask for
            if (plan.regularPrice != null) {
                Text(
                    stringResource(R.string.gold_kept_price),
                    style = MaterialTheme.typography.labelMedium,
                    fontWeight = FontWeight.Bold,
                    color = GoldColors.GoldDeep,
                    modifier = Modifier.testTag("gold_kept_${plan.id}"),
                )
            }
        }
        Column(horizontalAlignment = Alignment.End) {
            plan.regularPrice?.let {
                Text(
                    stringResource(R.string.gold_toman, toman(it.amount, locale)),
                    style = MaterialTheme.typography.bodySmall.copy(textDecoration = androidx.compose.ui.text.style.TextDecoration.LineThrough),
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            Text(stringResource(R.string.gold_toman, toman(plan.price.amount, locale)), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            plan.priceUsd?.let { Text("$" + dollars(it.amount, locale), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
        }
    }
}

private fun toman(rials: Long, locale: Locale): String = NumberFormat.getIntegerInstance(locale).format(rials / 10)

private fun dollars(cents: Long, locale: Locale): String =
    NumberFormat.getNumberInstance(locale).apply { minimumFractionDigits = if (cents % 100 == 0L) 0 else 2; maximumFractionDigits = 2 }.format(cents / 100.0)

/** "Welcome to gold": the medal springs in and gold confetti falls. Also the welcome gift's window ([title], [body]). */
@Composable
fun GoldWelcomeDialog(onDismiss: () -> Unit, title: String? = null, body: String? = null) {
    val pop = remember { Animatable(0.4f) }
    val fall = remember { Animatable(0f) }
    LaunchedEffect(Unit) { pop.animateTo(1f, spring(dampingRatio = Spring.DampingRatioMediumBouncy, stiffness = Spring.StiffnessLow)) }
    LaunchedEffect(Unit) { fall.animateTo(1f, tween(2_600, easing = LinearEasing)) }
    val pieces = remember { List(46) { Confetti(Random.nextFloat(), -Random.nextFloat() * 0.35f, Random.nextFloat() * 6.28f, 0.6f + Random.nextFloat()) } }
    Dialog(onDismissRequest = onDismiss) {
        Box(
            Modifier
                .clip(RoundedCornerShape(28.dp))
                .background(Brush.verticalGradient(listOf(GoldColors.NightSoft, GoldColors.Night)))
                .border(1.dp, GoldColors.Gold.copy(alpha = 0.6f), RoundedCornerShape(28.dp))
                .testTag("gold_welcome"),
        ) {
            Canvas(Modifier.matchParentSize()) {
                val t = fall.value
                pieces.forEachIndexed { i, p ->
                    val y = (p.start + t * p.speed * 1.3f) * size.height
                    if (y > size.height) return@forEachIndexed
                    val x = p.x * size.width + sin(p.phase + t * 9f) * 14f
                    val color = if (i % 3 == 0) GoldColors.GoldLight else if (i % 3 == 1) GoldColors.Gold else Color.White
                    drawRect(color.copy(alpha = 1f - t * 0.6f), topLeft = Offset(x, y), size = Size(7f + 5f * cos(p.phase + t * 12f), 12f))
                }
            }
            Column(
                Modifier.padding(horizontal = VaraghSpacing.Large, vertical = 28.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            ) {
                Box(
                    Modifier.size(84.dp).scale(pop.value).clip(CircleShape).background(GoldColors.gold).graphicsLayer { rotationZ = (1f - pop.value) * -40f },
                    contentAlignment = Alignment.Center,
                ) {
                    Icon(VaraghIcons.Premium, contentDescription = null, tint = GoldColors.Night, modifier = Modifier.size(50.dp))
                }
                Text(title ?: stringResource(R.string.gold_welcome_title), style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold, color = GoldColors.GoldLight, textAlign = TextAlign.Center)
                Text(body ?: stringResource(R.string.gold_welcome_body), style = MaterialTheme.typography.bodyLarge, color = Color.White.copy(alpha = 0.85f), textAlign = TextAlign.Center)
                Button(
                    onClick = onDismiss,
                    colors = ButtonDefaults.buttonColors(containerColor = GoldColors.Gold, contentColor = GoldColors.Night),
                    modifier = Modifier.fillMaxWidth().testTag("gold_welcome_ok"),
                ) { Text(stringResource(R.string.gold_welcome_ok), fontWeight = FontWeight.Bold) }
            }
        }
    }
}

/** One falling piece: where across, how far above the top it starts, its wobble and its speed. */
private class Confetti(val x: Float, val start: Float, val phase: Float, val speed: Float)

/** The welcome gift's window: "a gift from Varagh: gold until …", for the first installs (see the app shell). */
@Composable
fun GoldGiftDialog(status: PremiumStatus, onDismiss: () -> Unit) {
    val dates = rememberDateFormatter()
    GoldWelcomeDialog(
        onDismiss = onDismiss,
        title = stringResource(R.string.gold_gift_title),
        body = status.endsAt?.let { stringResource(R.string.gold_gift_body, dates.date(it)) } ?: stringResource(R.string.gold_gift_body_lifetime),
    )
}
