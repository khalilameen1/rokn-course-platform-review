package com.rokn.downloads

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class AttachmentFileValidationTest {
  @Test fun rejectsHtmlRegardlessOfBomOrDeclaredContentType() {
    for (charset in listOf(Charsets.UTF_8, Charsets.UTF_16LE, Charsets.UTF_16BE)) {
      val bytes = "\uFEFF  <!DOCTYPE html><html>Expired link</html>".toByteArray(charset)
      assertTrue(charset.name(), AttachmentFileValidation.prefixIsHtml(bytes))
    }
  }

  @Test fun acceptsBinaryFilesAndPlainText() {
    assertFalse(AttachmentFileValidation.prefixIsHtml(byteArrayOf(0x50, 0x4B, 3, 4)))
    assertFalse(AttachmentFileValidation.prefixIsHtml("Project instructions".toByteArray()))
    assertFalse(AttachmentFileValidation.prefixIsHtml(byteArrayOf()))
  }
}
