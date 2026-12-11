package com.rokn.session

import android.security.keystore.KeyPermanentlyInvalidatedException
import android.util.Base64
import com.facebook.react.bridge.Arguments
import com.facebook.react.bridge.Promise
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import java.security.KeyStore
import java.security.UnrecoverableKeyException
import javax.crypto.AEADBadTagException
import javax.crypto.Cipher
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/** Read-only import of sessions written before Expo SecureStore owned Android credentials. */
class RoknSecureSessionModule(context: ReactApplicationContext) : ReactContextBaseJavaModule(context) {
  override fun getName() = "RoknSessionImport"
  private val preferences by lazy { reactApplicationContext.getSharedPreferences("rokn_secure_session_v1", 0) }
  private val alias = "rokn_secure_session_key_v1"
  private fun keyStore() = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

  @ReactMethod
  fun read(promise: Promise) {
    try {
      val result = Arguments.createMap()
      val entries = preferences.all
      if (entries.isEmpty()) {
        promise.resolve(null)
        return
      }
      val key = keyStore().getKey(alias, null) as? SecretKey
      if (key != null) {
        for ((name, payload) in entries) {
          val parts = (payload as? String)?.split('.') ?: continue
          if (parts.size != 3 || parts[0] != "v1") continue
          try {
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, Base64.decode(parts[1], Base64.NO_WRAP)))
            val plaintext = cipher.doFinal(Base64.decode(parts[2], Base64.NO_WRAP))
            result.putString(name, String(plaintext, Charsets.UTF_8))
          } catch (_: IllegalArgumentException) {
            continue
          } catch (_: AEADBadTagException) {
            continue
          }
        }
      }
      promise.resolve(result)
    } catch (_: KeyPermanentlyInvalidatedException) {
      promise.resolve(Arguments.createMap())
    } catch (_: UnrecoverableKeyException) {
      promise.resolve(Arguments.createMap())
    } catch (error: Exception) {
      promise.reject("SESSION_IMPORT_FAILED", error)
    }
  }

  @ReactMethod
  fun finish(promise: Promise) {
    try {
      check(preferences.edit().clear().commit())
      val store = keyStore()
      if (store.containsAlias(alias)) store.deleteEntry(alias)
      promise.resolve(null)
    } catch (error: Exception) {
      promise.reject("SESSION_IMPORT_CLEANUP_FAILED", error)
    }
  }
}
