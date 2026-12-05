package com.rokn.reminders

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import androidx.core.content.getSystemService

internal fun StoredReminder.schedule(context: Context) {
  val intent = Intent(context, ReminderReceiver::class.java).apply {
    putExtra(ReminderReceiver.EXTRA_ID, id)
    putExtra(ReminderReceiver.EXTRA_TITLE, title)
    putExtra(ReminderReceiver.EXTRA_BODY, body)
    putExtra(ReminderReceiver.EXTRA_COURSE_ID, courseId)
    putExtra(ReminderReceiver.EXTRA_LINK, link)
    putExtra(ReminderReceiver.EXTRA_KIND, kind)
    putExtra(ReminderReceiver.EXTRA_IMAGE_URL, imageUrl)
    putExtra(ReminderReceiver.EXTRA_ACTION_LABEL, actionLabel)
  }
  val alarm = PendingIntent.getBroadcast(
    context, id, intent, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
  )
  requireNotNull(context.getSystemService<AlarmManager>())
    .setWindow(AlarmManager.RTC_WAKEUP, triggerAt, 10 * 60 * 1_000L, alarm)
}
