import React
import UIKit

@objc(RoknVideoCaptureCoverManager)
final class RoknVideoCaptureCoverManager: RCTViewManager {
  override func view() -> UIView! {
    RoknVideoCaptureCover()
  }

  override class func requiresMainQueueSetup() -> Bool { true }
}

private final class RoknVideoCaptureCover: UIView {
  private let captureOverlay = UIView()
  private var lastReportedCapture: Bool?

  @objc var onCaptureChange: RCTDirectEventBlock? {
    didSet {
      lastReportedCapture = nil
      refreshCapture()
    }
  }

  init() {
    super.init(frame: .zero)
    isUserInteractionEnabled = false
    accessibilityElementsHidden = true
    captureOverlay.backgroundColor = .black
    captureOverlay.frame = bounds
    captureOverlay.autoresizingMask = [.flexibleWidth, .flexibleHeight]
    addSubview(captureOverlay)

    if #available(iOS 18.0, *) {
      registerForTraitChanges([UITraitSceneCaptureState.self]) { (view: RoknVideoCaptureCover, _: UITraitCollection) in
        view.refreshCapture()
      }
    }
    NotificationCenter.default.addObserver(
      self,
      selector: #selector(screenCaptureDidChange(_:)),
      name: UIScreen.capturedDidChangeNotification,
      object: nil
    )
  }

  required init?(coder: NSCoder) { return nil }

  override func didMoveToWindow() {
    super.didMoveToWindow()
    refreshCapture()
  }

  @objc private func screenCaptureDidChange(_ notification: Notification) {
    refreshCapture()
  }

  private func refreshCapture() {
    guard let window else {
      captureOverlay.isHidden = false
      lastReportedCapture = nil
      return
    }

    let captured: Bool
    if #available(iOS 18.0, *), window.windowScene != nil,
       traitCollection.sceneCaptureState != .unspecified {
      captured = traitCollection.sceneCaptureState == .active
    } else {
      // The app delegate still owns the window on launches without a scene.
      captured = window.screen.isCaptured
    }

    // Cover the last decoded frame immediately, before React pauses AVPlayer.
    captureOverlay.isHidden = !captured
    if let onCaptureChange, lastReportedCapture != captured {
      lastReportedCapture = captured
      onCaptureChange(["captured": captured])
    }
  }
}
