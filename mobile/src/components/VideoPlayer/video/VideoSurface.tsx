import React from 'react';
import Animated from 'react-native-reanimated';
import {
  Platform,
  requireNativeComponent,
  StyleSheet,
  Text,
  View,
  type NativeSyntheticEvent,
  type ViewProps,
} from 'react-native';
import {RasterImage as Image} from '../../ui/RasterImage';
import Video, {BufferingStrategyType, ViewType} from 'react-native-video';
import {Fonts} from '../../../constants/styleConstants';
import {VideoChrome} from './VideoChrome';
import {playbackBitratesKbps} from '../../../config/playbackQuality';
import type {VideoController} from './useVideoController';

const VideoCaptureCover =
  Platform.OS === 'ios'
    ? requireNativeComponent<
        ViewProps & {
          onCaptureChange: (
            event: NativeSyntheticEvent<{captured: boolean}>,
          ) => void;
        }
      >('RoknVideoCaptureCover')
    : null;

// RNV v6 includes bufferConfig in native Source equality. Changing it when a
// paused preload becomes visible prepares that source again, losing its warm
// samples. Keep the same bounded Media3 policy for both players and let the
// library's memory-aware load control manage pressure.
const REEL_BUFFER_CONFIG = {
  minBufferMs: 4000,
  maxBufferMs: 10000,
  bufferForPlaybackMs: 600,
  bufferForPlaybackAfterRebufferMs: 2500,
  maxHeapAllocationPercent: 0.12,
  minBufferMemoryReservePercent: 0.15,
  initialBitrate: 750_000,
};

const VideoSurface = (controller: VideoController) => {
  const {data, playbackEligible, playbackPaused} = controller;
  const bitrateKbps = Math.min(
    playbackBitratesKbps[controller.effectiveQuality] ?? Infinity,
    data.networkMaxBitrateKbps ?? Infinity,
  );
  const showPlayer =
    controller.appIsActive &&
    controller.captureReady &&
    !controller.unsupportedSource;
  const videoKey = `${data.id}-${data.playbackSessionId || 'local'}-${
    data.playbackManifestRevision || 0
  }-${controller.effectiveQuality}-${
    controller.usingFallback ? 'fallback' : 'primary'
  }-${controller.retryKey}`;

  return (
    <View
      style={[
        styles.container,
        {width: controller.width, height: controller.height},
      ]}>
      {!controller.isLoaded && !!data.thumbnailUrl && (
        <Image
          accessibilityElementsHidden
          accessibilityIgnoresInvertColors
          importantForAccessibility="no"
          blurRadius={3}
          source={{uri: data.thumbnailUrl}}
          style={StyleSheet.absoluteFill}
        />
      )}
      {showPlayer && (
        <Animated.View
          pointerEvents="none"
          style={[StyleSheet.absoluteFill, controller.zoom.style]}>
          <Video
            key={videoKey}
            ref={controller.videoRef}
            source={controller.playerSource}
            resizeMode={controller.resizeMode}
            viewType={Platform.OS === 'android' ? ViewType.TEXTURE : undefined}
            shutterColor="#030507"
            paused={!playbackEligible || playbackPaused}
            muted={!playbackEligible}
            repeat={false}
            rate={controller.playbackSpeed}
            selectedVideoTrack={controller.selectedVideoTrack}
            {...(controller.captionsAvailable
              ? {
                  selectedTextTrack: controller.selectedTextTrack,
                  subtitleStyle: controller.subtitleStyle,
                }
              : {})}
            controls={false}
            playInBackground={false}
            playWhenInactive={false}
            allowsExternalPlayback={!controller.needsCaptureCover}
            progressUpdateInterval={playbackEligible ? 1000 : 2500}
            reportBandwidth={playbackEligible}
            ignoreSilentSwitch="ignore"
            mixWithOthers="inherit"
            disableFocus={!playbackEligible || controller.pausedByUser}
            automaticallyWaitsToMinimizeStalling
            preferredForwardBufferDuration={4}
            bufferingStrategy={
              Platform.OS === 'android'
                ? BufferingStrategyType.DEPENDING_ON_MEMORY
                : undefined
            }
            preventsDisplaySleepDuringVideoPlayback={
              playbackEligible && !playbackPaused
            }
            onAudioBecomingNoisy={controller.handleAudioBecomingNoisy}
            onAudioFocusChanged={controller.handleAudioFocusChanged}
            style={StyleSheet.absoluteFill}
            bufferConfig={REEL_BUFFER_CONFIG}
            maxBitRate={Number.isFinite(bitrateKbps) ? bitrateKbps * 1000 : 0}
            {...controller.videoEventHandlers}
          />
        </Animated.View>
      )}

      {VideoCaptureCover && controller.needsCaptureCover && (
        <VideoCaptureCover
          key={data.id}
          pointerEvents="none"
          style={StyleSheet.absoluteFill}
          onCaptureChange={event =>
            controller.onCaptureChange(event.nativeEvent.captured)
          }
        />
      )}

      {controller.captureActive && (
        <View pointerEvents="none" style={styles.captureNotice}>
          <Text accessibilityRole="alert" style={styles.captureText}>
            أوقف تسجيل الشاشة أو مشاركتها لمتابعة الدرس
          </Text>
        </View>
      )}

      {!controller.controlsHidden && !controller.captureActive && (
        <VideoChrome
          bottomInset={controller.bottomInset}
          captionsAvailable={controller.captionsAvailable}
          captionsEnabled={controller.captionsEnabled}
          currentTime={controller.currentTime}
          failureKind={controller.failureKind}
          isBuffering={controller.isBuffering}
          isLoaded={controller.isLoaded}
          onRetry={controller.retryPlayback}
          onSeekBy={controller.seekBy}
          onTogglePaused={controller.togglePaused}
          onToggleCaptions={controller.toggleCaptions}
          onResetZoom={controller.zoom.reset}
          zoomGesture={controller.zoom.gesture}
          zoomed={controller.zoom.zoomed}
          onTrackWidth={controller.setTrackWidth}
          onPreview={controller.setPreviewTime}
          onFinishScrub={controller.finishScrub}
          pausedByUser={playbackPaused}
          previewTime={controller.previewTime}
          recoveryMessage={controller.recoveryMessage}
          sourceFailed={controller.sourceFailed}
          timeline={controller.timeline}
          trackWidth={controller.trackWidth}
          unsupportedSource={controller.unsupportedSource}
        />
      )}
    </View>
  );
};

export default VideoSurface;

const styles = StyleSheet.create({
  container: {
    backgroundColor: '#030507',
    overflow: 'hidden',
  },
  captureNotice: {
    ...StyleSheet.absoluteFillObject,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 36,
  },
  captureText: {
    color: '#fff',
    fontFamily: Fonts.semiBold,
    fontSize: 16,
    textAlign: 'center',
  },
});
