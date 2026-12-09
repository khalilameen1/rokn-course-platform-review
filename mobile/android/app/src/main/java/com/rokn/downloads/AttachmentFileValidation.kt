package com.rokn.downloads

import android.app.DownloadManager
import android.content.Context
import java.io.IOException

internal object AttachmentFileValidation {
  fun isHtml(context: Context, manager: DownloadManager, id: Long): Boolean {
    val mime = manager.getMimeTypeForDownloadedFile(id).orEmpty().substringBefore(';').trim().lowercase()
    if (mime == "text/html" || mime == "application/xhtml+xml") return true
    val uri = manager.getUriForDownloadedFile(id)
      ?: throw IOException("The downloaded file URI is unavailable")
    // A provider read failure is not a negative HTML check. Let the caller keep
    // the completed file and its validation receipt for a later attempt.
    val stream = context.contentResolver.openInputStream(uri)
      ?: throw IOException("The downloaded file provider is unavailable")
    val prefix = stream.use {
      val bytes = ByteArray(512)
      val count = it.read(bytes)
      if (count > 0) bytes.copyOf(count) else byteArrayOf()
    }
    return prefixIsHtml(prefix)
  }

  internal fun prefixIsHtml(bytes: ByteArray): Boolean {
    val charset = when {
      bytes.size >= 2 && bytes[0] == 0xFF.toByte() && bytes[1] == 0xFE.toByte() -> Charsets.UTF_16LE
      bytes.size >= 2 && bytes[0] == 0xFE.toByte() && bytes[1] == 0xFF.toByte() -> Charsets.UTF_16BE
      else -> Charsets.UTF_8
    }
    val prefix = String(bytes, charset)
    return Regex("^\\s*\\uFEFF?\\s*(<!doctype\\s+html|<html\\b|<head\\b|<body\\b)", RegexOption.IGNORE_CASE)
      .containsMatchIn(prefix)
  }
}
