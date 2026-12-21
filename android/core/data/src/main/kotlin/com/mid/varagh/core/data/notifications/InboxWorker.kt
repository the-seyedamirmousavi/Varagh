package com.mid.varagh.core.data.notifications

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.InboxRepository
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import java.util.concurrent.TimeUnit

/**
 * Checks the server inbox in the background and shows waiting notifications. The check-in also records that the
 * app is still on the phone, so it runs when notifications are switched off and leaves the messages on the server.
 */
@HiltWorker
class InboxWorker @AssistedInject constructor(
    @Assisted context: Context,
    @Assisted params: WorkerParameters,
    private val inbox: InboxRepository,
    private val notifier: InboxNotifier,
) : CoroutineWorker(context, params) {

    override suspend fun doWork(): Result = try {
        inbox.fetch(deliver = notifier.canShow()).forEach(notifier::show)
        markCheckedIn(applicationContext)
        Result.success()
    } catch (e: VaraghException.Network) {
        if (runAttemptCount < MAX_ATTEMPTS) Result.retry() else Result.success()
    } catch (e: VaraghException) {
        Result.success() // an answer we cannot use: the next check-in tries again, not a loop now
    }

    companion object {
        private const val MAX_ATTEMPTS = 3
        private const val PERIODIC = "varagh-inbox-periodic"
        private const val NOW = "varagh-inbox-now"
        private const val PREFS = "varagh_inbox"
        private const val KEY_LAST = "last_check_in"

        private const val PERIOD_HOURS = 1L

        /**
         * Keeps the background check scheduled. On start, also checks immediately if the last successful check-in
         * is at least an hour old or the device has never checked in.
         */
        fun schedule(context: Context, now: Long = System.currentTimeMillis()) {
            val workManager = WorkManager.getInstance(context)
            val online = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
            workManager.enqueueUniquePeriodicWork(
                PERIODIC,
                ExistingPeriodicWorkPolicy.UPDATE,
                PeriodicWorkRequestBuilder<InboxWorker>(PERIOD_HOURS, TimeUnit.HOURS).setConstraints(online).build(),
            )
            if (dueNow(lastCheckIn(context), now)) {
                workManager.enqueueUniqueWork(NOW, ExistingWorkPolicy.KEEP, OneTimeWorkRequestBuilder<InboxWorker>().setConstraints(online).build())
            }
        }

        /** True when a check-in on start is due. */
        fun dueNow(lastCheckIn: Long, now: Long): Boolean = lastCheckIn <= 0L || now - lastCheckIn >= TimeUnit.HOURS.toMillis(PERIOD_HOURS)

        private fun lastCheckIn(context: Context): Long =
            context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getLong(KEY_LAST, 0L)

        private fun markCheckedIn(context: Context) {
            context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putLong(KEY_LAST, System.currentTimeMillis()).apply()
        }
    }
}
