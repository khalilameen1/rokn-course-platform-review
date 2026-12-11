package com.rokn.auth

import androidx.activity.ComponentActivity
import androidx.activity.result.contract.ActivityResultContracts
import androidx.credentials.CredentialManager
import androidx.credentials.CustomCredential
import androidx.credentials.GetCredentialRequest
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.lifecycle.lifecycleScope
import com.facebook.react.ReactPackage
import com.facebook.react.bridge.NativeModule
import com.facebook.react.bridge.Promise
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import com.facebook.react.uimanager.ViewManager
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption
import com.google.android.libraries.identity.googleid.GoogleIdTokenCredential
import com.google.android.gms.common.ConnectionResult
import com.google.android.gms.common.GoogleApiAvailability
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import java.util.UUID

class GoogleSignInPackage : ReactPackage {
  override fun createNativeModules(context: ReactApplicationContext): List<NativeModule> =
    listOf(GoogleSignInModule(context))

  override fun createViewManagers(context: ReactApplicationContext): List<ViewManager<*, *>> = emptyList()
}

private class GoogleSignInModule(private val context: ReactApplicationContext) : ReactContextBaseJavaModule(context) {
  override fun getName() = "RoknGoogleSignIn"

  private suspend fun ensurePlayServices(activity: ComponentActivity): Boolean {
    val services = GoogleApiAvailability.getInstance()
    // credentials-play-services-auth 1.5 requires this version for Google sign-in.
    val minimum = 230_815_045
    val status = services.isGooglePlayServicesAvailable(activity, minimum)
    if (status == ConnectionResult.SUCCESS) return true
    check(services.getErrorResolutionIntent(activity, status, null) != null) { "Google Play services unavailable" }

    val dismissed = CompletableDeferred<Unit>()
    val launcher = activity.activityResultRegistry.register(
      "rokn.google.update." + UUID.randomUUID(),
      ActivityResultContracts.StartIntentSenderForResult(),
    ) { dismissed.complete(Unit) }
    try {
      check(services.showErrorDialogFragment(activity, status, launcher) { dismissed.complete(Unit) })
      dismissed.await()
    } finally {
      launcher.unregister()
    }
    // The store can return RESULT_CANCELED even when it installed the update.
    return services.isGooglePlayServicesAvailable(activity, minimum) == ConnectionResult.SUCCESS
  }

  @ReactMethod
  fun signIn(clientId: String, nonce: String, promise: Promise) {
    val activity = context.currentActivity as? ComponentActivity
    if (activity == null || activity.isFinishing || activity.isDestroyed) {
      promise.reject("LOGIN_UNAVAILABLE", "No active sign-in window")
      return
    }
    activity.lifecycleScope.launch {
      try {
        if (!ensurePlayServices(activity)) {
          promise.reject("LOGIN_CANCELLED", "Play services update dismissed")
          return@launch
        }
        val option = GetSignInWithGoogleOption.Builder(clientId).setNonce(nonce).build()
        val request = GetCredentialRequest.Builder().addCredentialOption(option).build()
        val credential = CredentialManager.create(activity).getCredential(activity, request).credential
        if (credential !is CustomCredential || credential.type != GoogleIdTokenCredential.TYPE_GOOGLE_ID_TOKEN_CREDENTIAL) {
          promise.reject("LOGIN_SESSION_INVALID", "Unexpected credential")
          return@launch
        }
        promise.resolve(GoogleIdTokenCredential.createFrom(credential.data).idToken)
      } catch (cancelled: GetCredentialCancellationException) {
        promise.reject("LOGIN_CANCELLED", "Account selection cancelled")
      } catch (cancelled: CancellationException) {
        promise.reject("LOGIN_CANCELLED", "Sign-in interrupted")
        throw cancelled
      } catch (error: Exception) {
        promise.reject("LOGIN_UNAVAILABLE", "Google sign-in unavailable")
      }
    }
  }
}
