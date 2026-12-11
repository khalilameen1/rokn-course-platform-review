import React, {useState} from 'react';
import {Pressable, Text, View} from 'react-native';
import {RasterImage as Image} from '../../../components/ui/RasterImage';
import {certificateStyles as styles} from './styles';

type CertificateArtifactPreviewProps = {
  certificateUrl?: string;
  courseTitle: string;
  compact?: boolean;
  pending?: boolean;
  retryScheduled?: boolean;
  onOpenVerification?: () => void;
  onImageStatus?: (loaded: boolean) => void;
};

/** The issued backend artifact is the only full certificate preview. */
export const CertificateArtifactPreview = (
  props: CertificateArtifactPreviewProps,
) => (
  // A different credential owns a fresh image state. Late events from its
  // predecessor cannot change this certificate's size or loading state.
  <CertificateArtifactImage
    key={props.certificateUrl || 'pending'}
    {...props}
  />
);

const CertificateArtifactImage = ({
  certificateUrl,
  courseTitle,
  compact = false,
  pending = false,
  retryScheduled = false,
  onOpenVerification,
  onImageStatus,
}: CertificateArtifactPreviewProps) => {
  const [artifactFailed, setArtifactFailed] = useState(!certificateUrl);
  const [artifactLoaded, setArtifactLoaded] = useState(false);
  const [aspectRatio, setAspectRatio] = useState(
    styles.artifactPreview.aspectRatio,
  );

  if (!compact && artifactFailed && !pending && !retryScheduled) {
    return (
      <View style={styles.previewError}>
        <Text accessibilityRole="alert" style={styles.previewErrorText}>
          تعذّر تحميل صورة الشهادة
        </Text>
        {certificateUrl && (
          <Pressable
            accessibilityRole="button"
            style={({pressed}) => [
              styles.primaryAction,
              pressed && styles.primaryActionPressed,
            ]}
            onPress={() => {
              setArtifactLoaded(false);
              setArtifactFailed(false);
            }}>
            <Text style={styles.primaryActionText}>إعادة تحميل الشهادة</Text>
          </Pressable>
        )}
        {onOpenVerification && (
          <Pressable
            accessibilityRole="button"
            onPress={onOpenVerification}
            style={styles.secondaryAction}>
            <Text style={styles.secondaryActionText}>افتح رابط التحقق</Text>
          </Pressable>
        )}
      </View>
    );
  }

  return (
    <View
      testID="certificate-artifact-preview"
      style={[styles.artifactPreview, {aspectRatio}]}>
      {!artifactLoaded && (
        <View
          style={[
            styles.artifactState,
            compact && styles.artifactStateCompact,
          ]}>
          <Text
            accessibilityRole="text"
            style={[
              styles.artifactStateText,
              compact && styles.artifactStateTextCompact,
            ]}>
            {artifactFailed
              ? retryScheduled
                ? 'سنعيد التجهيز تلقائيًا'
                : pending
                ? 'نجهّز الشهادة'
                : 'تعذّر تحميل صورة الشهادة'
              : 'جارٍ تحميل الشهادة'}
          </Text>
        </View>
      )}
      {!!certificateUrl && !artifactFailed && (
        <Image
          accessibilityLabel={`شهادة ${courseTitle}`}
          accessibilityRole="image"
          onError={() => {
            setArtifactFailed(true);
            onImageStatus?.(false);
          }}
          onLoad={({nativeEvent: {source}}) => {
            const imageAspectRatio = source.width / source.height;
            if (
              Number.isFinite(source.width) &&
              Number.isFinite(source.height) &&
              source.width > 0 &&
              source.height > 0 &&
              Number.isFinite(imageAspectRatio) &&
              imageAspectRatio > 0
            ) {
              setAspectRatio(imageAspectRatio);
            }
            setArtifactLoaded(true);
            onImageStatus?.(true);
          }}
          progressiveRenderingEnabled
          resizeMethod="resize"
          resizeMode="contain"
          source={{uri: certificateUrl}}
          style={[
            styles.artifactImage,
            !artifactLoaded && styles.artifactImageLoading,
          ]}
        />
      )}
    </View>
  );
};
