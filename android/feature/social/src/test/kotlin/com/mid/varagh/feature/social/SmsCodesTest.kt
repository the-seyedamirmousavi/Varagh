package com.mid.varagh.feature.social

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class SmsCodesTest {
    @Test
    fun `finds the code in the sign-in message`() {
        val message = "✨ به ورق خوش آمدید!\n\nکد ورود شما: 482913\n\nبرای حفظ امنیت حساب کاربری‌تان، لطفاً این کد را در اختیار هیچ‌کس قرار ندهید.\n\nورق؛ تجربه‌ای تازه در دنیای کتاب و مطالعه 📚"
        assertEquals("482913", SmsCodes.extract(message))
    }

    @Test
    fun `accepts Persian digits`() {
        assertEquals("482913", SmsCodes.extract("کد ورود شما: ۴۸۲۹۱۳"))
    }

    @Test
    fun `a message without a code gives null`() {
        assertNull(SmsCodes.extract("سلام، خوش آمدید"))
        assertNull(SmsCodes.extract("123"))
    }
}
