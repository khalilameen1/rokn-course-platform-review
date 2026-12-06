import {truncateToCodePointLimit} from '../../../utils/unicodeText';
import {ScrollView, Modal, useWindowDimensions} from 'react-native';
import Svg, {Path, Circle} from 'react-native-svg';
import React from 'react';
import {Pressable, Text, TextInput, View} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import Button from '../../../components/touchables/Button';

import {StatusView} from '../../../components/ui/PremiumUI';
import {
  CERTIFICATE_NAME_MAX_LENGTH,
  certificateHolderName,
} from '../../../utils/certificateHolderName';
import {Palette} from '../../../constants/designSystem';

import {CertificateArtifactPreview} from './CertificateArtifactPreview';
import {certificateStyles as styles} from './styles';
import type {useCertificatesController} from './useCertificatesController';

type Controller = ReturnType<typeof useCertificatesController>;

type CertificateReadState = Pick<
  Controller,
  'loadError' | 'loading' | 'mutationReady' | 'loadCertificates'
>;

export const CertificateUnavailableNotice = ({
  count,
  onContactSupport,
}: {
  count: number;
  onContactSupport: () => void;
}) => (
  <StatusView
    state="error"
    title={count === 1 ? 'تعذّر عرض الشهادة' : 'تعذّر عرض بعض الشهادات'}
    actionLabel="تواصل مع الدعم"
    onAction={onContactSupport}
  />
);

/** A failed status read is retried as a read, never as artifact generation. */
export const CertificateReadError = ({
  controller,
}: {
  controller: CertificateReadState;
}) => {
  if (!controller.loadError || controller.loading) return null;
  return (
    <StatusView
      state="error"
      title="تعذّر تحديث الشهادة"
      description={controller.loadError}
      actionLabel="إعادة المحاولة"
      onAction={
        controller.mutationReady
          ? () => void controller.loadCertificates()
          : undefined
      }
    />
  );
};

export const CertificateNameForm = ({
  controller,
  onCancel,
  inCourse = false,
}: {
  controller: CertificateReadState &
    Pick<
      Controller,
      | 'issueCourse'
      | 'issueName'
      | 'issueReady'
      | 'issuing'
      | 'setIssueName'
      | 'confirmIssueCertificate'
    >;
  onCancel: () => void;
  inCourse?: boolean;
}) => (
  <>
    <CertificateReadError controller={controller} />
    <View
      style={{
        direction: 'rtl',
        flexDirection: 'row',
        alignItems: 'center',
        gap: 8,
      }}>
      <Text
        accessibilityRole="header"
        style={[styles.detailTitle, {flex: 1, fontSize: 20, lineHeight: 31}]}>
        {controller.issueCourse?.title}
      </Text>
      {!inCourse && (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="إلغاء"
          disabled={controller.issuing}
          onPress={onCancel}
          style={{
            width: 48,
            height: 48,
            justifyContent: 'center',
            alignItems: 'center',
          }}>
          <Svg width={18} height={18} viewBox="0 0 24 24">
            <Path
              d="m5 5 14 14M19 5 5 19"
              stroke="#c2cbd7"
              strokeWidth={1.7}
              strokeLinecap="round"
            />
          </Svg>
        </Pressable>
      )}
    </View>
    <Text style={[styles.issueHint, {color: Palette.text, marginBottom: 5}]}>
      اكتب اسمك الثلاثي بالعربي
    </Text>
    <TextInput
      accessibilityLabel="اكتب اسمك الثلاثي بالعربي"
      autoCapitalize="words"
      editable={!controller.issuing}
      onChangeText={value =>
        controller.setIssueName(truncateToCodePointLimit(value, CERTIFICATE_NAME_MAX_LENGTH))
      }
      placeholder="اسمك الكامل"
      placeholderTextColor={Palette.textFaint}
      style={styles.issueInput}
      value={controller.issueName}
    />
    <Text style={[styles.issueHint, {fontSize: 13, marginBottom: 14}]}>
      لا يمكن تغيير الاسم بعد الإصدار
    </Text>
    <Button
      disable={
        !certificateHolderName(controller.issueName) ||
        !controller.issueReady
      }
      loader={controller.issuing}
      onPress={() => void controller.confirmIssueCertificate()}
      title="إصدار الشهادة"
    />
  </>
);

/** Profile and course entry display the same server artifact and native actions. */
type CertificateDetailProps = {
  controller: Pick<
    Controller,
    | 'loadCertificates'
    | 'selectedCertificate'
    | 'activeCourseTitle'
    | 'activeCredential'
    | 'activeCertificateQrDestination'
    | 'shareCertificate'
    | 'saveCertificate'
    | 'cancelCertificateDownload'
    | 'openCertificate'
  >;
};
export const CertificateDetailContent = (props: CertificateDetailProps) => (
  <IssuedCertificateDetail key={props.controller.activeCredential} {...props} />
);

const IssuedCertificateDetail = ({controller}: CertificateDetailProps) => {
  const insets = useSafeAreaInsets();

  const {
    selectedCertificate,
    activeCourseTitle,

    shareCertificate,
    saveCertificate,
    cancelCertificateDownload,
  } = controller;

  const zoomScroller = React.useRef<ScrollView>(null);
  const [zoom, setZoom] = React.useState(false);
  const [imageReady, setImageReady] = React.useState(false);
  const {width, height} = useWindowDimensions();
  const imageUrl = selectedCertificate?.certificateUrl;

  const imageWidth = Math.max(
    100,
    Math.min(width - 24, ((height - 155) * 28) / 19),
  );
  return (
    <View style={{flex: 1}}>
      <View style={{flex: 1, alignItems: 'center', justifyContent: 'center'}}>
        <View
          style={{
            width: imageWidth,
            maxWidth: '100%',
            overflow: 'hidden',
            borderRadius: 3,
          }}>
          <CertificateArtifactPreview
            certificateUrl={imageUrl}
            courseTitle={activeCourseTitle}
            onImageStatus={loaded => {
              setImageReady(loaded);
            }}
            onReload={controller.loadCertificates}
          />
          {imageReady && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="تكبير الشهادة"
              onPress={() => setZoom(true)}
              style={{
                position: 'absolute',
                top: 0,
                left: 0,
                right: 0,
                bottom: 0,
              }}
            />
          )}
        </View>
      </View>
      <View
        style={{
          direction: 'rtl',
          flexDirection: 'row',
          alignItems: 'center',
          justifyContent: 'space-evenly',
          flexWrap: 'wrap',
          borderTopWidth: 1,
          borderColor: Palette.lineSoft,
          paddingVertical: 8,
          paddingBottom: Math.max(8, insets.bottom),
        }}>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="مشاركة رابط الشهادة"
          onPress={shareCertificate}
          style={actionStyle}>
          <Svg width={22} height={22} viewBox="0 0 24 24">
            <Path
              d="m7.6 10.7 8.5-4.9m-8.5 7.5 8.5 4.9"
              stroke={Palette.text}
              strokeWidth={1.7}
              fill="none"
            />
            <Circle cx="5.4" cy="12" r="2.8" {...iconStyle} />
            <Circle cx="18.6" cy="4.6" r="2.8" {...iconStyle} />
            <Circle cx="18.6" cy="19.4" r="2.8" {...iconStyle} />
          </Svg>
          <Text style={styles.secondaryActionText}>مشاركة</Text>
        </Pressable>
        {(selectedCertificate?.certificatePdfUrl || imageUrl) && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={
              cancelCertificateDownload
                ? `إلغاء تنزيل شهادة ${activeCourseTitle || 'الكورس'}`
                : 'حفظ الشهادة'
            }
            onPress={cancelCertificateDownload || saveCertificate}
            style={actionStyle}>
            <Svg width={22} height={22} viewBox="0 0 24 24">
              <Path
                d={
                  cancelCertificateDownload
                    ? 'M6 6l12 12M18 6 6 18'
                    : 'M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4'
                }
                {...iconStyle}
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </Svg>
            <Text style={styles.secondaryActionText}>
              {cancelCertificateDownload ? 'إلغاء التنزيل' : 'حفظ'}
            </Text>
          </Pressable>
        )}
      </View>
      <Modal
        visible={zoom}
        transparent={false}
        onRequestClose={() => setZoom(false)}>
        <View
          accessibilityViewIsModal
          style={{
            flex: 1,
            backgroundColor: Palette.canvas,
            paddingTop: insets.top,
          }}>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إغلاق الشهادة المكبرة"
            onPress={() => setZoom(false)}
            style={{
              minHeight: 52,
              justifyContent: 'center',
              alignItems: 'center',
              paddingHorizontal: 20,
              alignSelf: 'flex-end',
              minWidth: 72,
            }}>
            <Text style={styles.secondaryActionText}>إغلاق</Text>
          </Pressable>
          {zoom && (
            <ScrollView>
              <ScrollView
                horizontal
                ref={zoomScroller}
                style={{direction: 'ltr'}}
                onContentSizeChange={w =>
                  zoomScroller.current?.scrollTo({
                    x: Math.max(0, (w - width) / 2),
                    animated: false,
                  })
                }
                contentContainerStyle={{
                  alignItems: 'center',
                  minHeight: height - 64,
                }}>
                <View
                  style={{
                    width: Math.max(850, width),
                    height: (Math.max(850, width) * 19) / 28,
                  }}>
                  <CertificateArtifactPreview
                    certificateUrl={imageUrl}
                    courseTitle={activeCourseTitle}
                  />
                </View>
              </ScrollView>
            </ScrollView>
          )}
        </View>
      </Modal>
    </View>
  );
};
const iconStyle = {stroke: Palette.text, strokeWidth: 1.7, fill: 'none'};
const actionStyle = {
  minHeight: 48,
  minWidth: 80,
  paddingHorizontal: 8,
  flexDirection: 'row',
  alignItems: 'center',
  justifyContent: 'center',
  gap: 8,
} as const;
