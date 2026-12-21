package com.mid.varagh.core.designsystem.component

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.produceState
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import kotlin.math.PI
import kotlin.math.cos
import kotlin.math.sin
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.R
import kotlinx.coroutines.delay

@Composable
fun isGoldMembershipActive(until: Long?): Boolean {
    if (until == null || until <= System.currentTimeMillis()) return false
    val active by produceState(true, until) {
        value = true
        delay((until - System.currentTimeMillis()).coerceAtLeast(0))
        value = false
    }
    return active
}

@Composable
fun GoldMemberCheck(until: Long?) {
    if (isGoldMembershipActive(until)) {
        val label = stringResource(R.string.gold_member_check)
        Canvas(Modifier.size(18.dp).semantics { contentDescription = label }) {
            val seal = Path()
            val radius = size.minDimension / 2
            repeat(96) { step ->
                val angle = step * 2 * PI / 96
                val edge = radius * (0.90 + 0.075 * cos(8 * angle))
                val x = center.x + (sin(angle) * edge).toFloat()
                val y = center.y - (cos(angle) * edge).toFloat()
                if (step == 0) seal.moveTo(x, y) else seal.lineTo(x, y)
            }
            seal.close()
            drawPath(seal, Brush.linearGradient(listOf(Color(0xFFFFDA72), Color(0xFFD88A24)),
                end = Offset(size.width, size.height)))

            val start = Offset(size.width * .29f, size.height * .51f)
            val middle = Offset(size.width * .44f, size.height * .65f)
            val end = Offset(size.width * .71f, size.height * .36f)
            val stroke = size.minDimension * .105f
            val check = Color(0xFF402600)
            drawLine(check, start, middle, stroke, StrokeCap.Round)
            drawLine(check, middle, end, stroke, StrokeCap.Round)
        }
    }
}
