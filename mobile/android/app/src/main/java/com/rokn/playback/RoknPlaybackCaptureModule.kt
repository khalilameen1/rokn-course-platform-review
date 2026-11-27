package com.rokn.playback

import android.view.Window
import android.view.WindowManager.LayoutParams.FLAG_SECURE
import com.facebook.react.bridge.LifecycleEventListener
import com.facebook.react.bridge.Promise
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import com.facebook.react.bridge.UiThreadUtil

/** Own the secure window flag while a protected lesson can be displayed. */
class RoknPlaybackCaptureModule(
    private val context: ReactApplicationContext,
) : ReactContextBaseJavaModule(context), LifecycleEventListener {
    private val owners = mutableSetOf<String>()
    private var ownedWindow: Window? = null
    private var invalidated = false

    override fun getName() = "RoknPlaybackCapture"

    override fun initialize() {
        super.initialize()
        context.addLifecycleEventListener(this)
    }

    @ReactMethod
    fun setProtected(owner: String, enabled: Boolean, promise: Promise) {
        UiThreadUtil.runOnUiThread {
            if (invalidated) {
                promise.resolve(false)
                return@runOnUiThread
            }
            if (enabled) owners.add(owner) else owners.remove(owner)
            val window = context.currentActivity?.window
            updateWindow(window)
            promise.resolve(window != null && window.attributes.flags and FLAG_SECURE != 0)
        }
    }

    override fun onHostResume() {
        if (!invalidated) updateWindow(context.currentActivity?.window)
    }

    override fun onHostPause() = Unit

    override fun onHostDestroy() = updateWindow(null)

    override fun invalidate() {
        context.removeLifecycleEventListener(this)
        UiThreadUtil.runOnUiThread {
            invalidated = true
            owners.clear()
            updateWindow(null)
        }
        super.invalidate()
    }

    private fun updateWindow(window: Window?) {
        if (ownedWindow != window || owners.isEmpty()) {
            ownedWindow?.clearFlags(FLAG_SECURE)
            ownedWindow = null
        }
        // The same platform flag used by Expo ScreenCapture. Only clear it
        // when this module added it, so other window owners keep their flag.
        if (window != null && owners.isNotEmpty() && window.attributes.flags and FLAG_SECURE == 0) {
            window.addFlags(FLAG_SECURE)
            ownedWindow = window
        }
    }
}
