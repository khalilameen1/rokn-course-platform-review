import React, {useEffect, useState} from 'react';
import {
  Alert,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {ManagedArticle} from './ManagedArticle';
import {useNavigation} from '@react-navigation/native';
import {Container, Content} from '../../components/containers/Containers';
import {ResponsiveFrame} from '../../components/ui/PremiumUI';
import {AccordionArrowDown, AccordionArrowUp} from '../../assets/SVG';
import HeaderWithBack from '../../components/view/HeaderWithBack';
import {
  Palette,
  Spacing,
  Type,
  textDirection,
} from '../../constants/designSystem';
import {
  bundledPublicContent,
  getPublicContent,
  type PublicContentDocument,
  type PublicContentPage,
} from '../../services/publicContent';
import {useSelector} from 'react-redux';
import {extractApiToken} from '../../services/accountStorage';
import {openPublicContact} from '../../services/openPublicContact';
import {accountDeletionUrl} from '../../services/publicLinks';
import {openExternalUrlOnce} from '../../services/systemActions';
import type {RootState} from '../../store/store';
import type {RootNavigation} from '../../navigation/types';

export default function InformationPage({page}: {page: PublicContentPage}) {
  return <InformationDocument key={page} page={page} />;
}

function InformationDocument({page}: {page: PublicContentPage}) {
  const [indexOpen, setIndexOpen] = useState(false);
  const scroller = React.useRef<ScrollView | null>(null);
  const anchors = React.useRef<Record<number, View | null>>({});
  const navigation = useNavigation<RootNavigation>();
  const authenticated = useSelector((state: RootState) =>
    Boolean(extractApiToken(state.auth.userData)),
  );
  const [document, setDocument] = useState<PublicContentDocument | null>(null);

  useEffect(() => {
    let active = true;
    const display = (content: PublicContentDocument) => {
      if (active) setDocument(content);
    };
    void getPublicContent(page, display).then(display);
    return () => {
      active = false;
    };
  }, [page]);

  if (!document) {
    return (
      <Container noPadding>
        <HeaderWithBack title={bundledPublicContent(page).title} />
      </Container>
    );
  }

  const inline =
    page === 'returns' &&
    document.sections.some(s => s.title === 'كيف تقدم الطلب؟');
  const contact = (
    <Pressable
      accessibilityRole="button"
      style={[styles.link, {alignSelf: 'stretch'}]}
      onPress={() => {
        if (authenticated) navigation.navigate('Feedback');
        else void openPublicContact();
      }}>
      <Text style={styles.linkText}>{document.contact_label}</Text>
    </Pressable>
  );
  return (
    <Container noPadding>
      <Content
        noPadding
        controls={view => {
          scroller.current = view;
        }}>
        <ResponsiveFrame style={styles.frame}>
          <HeaderWithBack title={document.title} />
          <View style={styles.article}>
            {!!document.last_updated && (
              <Text style={styles.updated}>{document.last_updated}</Text>
            )}
            {!!document.intro_title && (
              <Text accessibilityRole="header" style={styles.heading}>
                {document.intro_title}
              </Text>
            )}
            {!!document.intro_text && (
              <Text selectable style={styles.paragraph}>
                {page === 'terms'
                  ? document.intro_text
                      .split(/(سياسة الخصوصية)/g)
                      .map((part, k) =>
                        k % 2 ? (
                          <Text
                            key={k}
                            accessibilityRole="link"
                            style={{
                              color: Palette.primaryText,
                              textDecorationLine: 'underline',
                            }}
                            onPress={() =>
                              navigation.navigate('PrivacyPolicy')
                            }>
                            {part}
                          </Text>
                        ) : (
                          part
                        ),
                      )
                  : document.intro_text}
              </Text>
            )}
            {(page === 'terms' || page === 'privacy') &&
              document.sections.filter(s => s.title).length > 1 && (
                <View
                  style={{
                    marginTop: 18,
                    borderTopWidth: 1,
                    borderBottomWidth: 1,
                    borderColor: Palette.line,
                  }}>
                  <Pressable
                    accessibilityRole="button"
                    aria-expanded={indexOpen}
                    onPress={() => setIndexOpen(!indexOpen)}
                    style={{
                      flexDirection: 'row',
                      direction: 'rtl',
                      alignItems: 'center',
                      justifyContent: 'space-between',
                      minHeight: 48,
                    }}>
                    <Text style={[styles.heading, {fontSize: 16}]}>
                      {page === 'terms' ? 'فهرس الشروط' : 'فهرس الخصوصية'}
                    </Text>
                    {indexOpen ? (
                      <AccordionArrowUp width={14} height={14} />
                    ) : (
                      <AccordionArrowDown width={14} height={14} />
                    )}
                  </Pressable>
                  {indexOpen &&
                    document.sections.map(
                      (s, i) =>
                        s.title && (
                          <Pressable
                            key={i}
                            accessibilityRole="link"
                            style={{minHeight: 44, justifyContent: 'center'}}
                            onPress={() => {
                              setIndexOpen(false);
                              requestAnimationFrame(() =>
                                requestAnimationFrame(() => {
                                  const el = anchors.current[i];
                                  const scroll = scroller.current;
                                  const content = scroll?.getInnerViewNode();
                                  if (el && scroll && content)
                                    el.measureLayout(
                                      content,
                                      (_, y) =>
                                        scroll.scrollTo({y, animated: true}),
                                      () => {},
                                    );
                                }),
                              );
                            }}>
                            <Text style={styles.linkText}>{s.title}</Text>
                          </Pressable>
                        ),
                    )}
                </View>
              )}
            {document.managedHtml ? (
              <ManagedArticle html={document.managedHtml} />
            ) : (
              document.sections.map((section, index) => (
                <View
                  collapsable={false}
                  ref={el => {
                    anchors.current[index] = el;
                  }}
                  key={`${page}-${index}`}
                  style={index === 0 && inline ? undefined : styles.section}>
                  {!!section.title && (
                    <Text accessibilityRole="header" style={styles.heading}>
                      {section.title}
                    </Text>
                  )}
                  {section.body.map((paragraph, paragraphIndex) => (
                    <Text
                      selectable
                      key={paragraphIndex}
                      style={styles.paragraph}>
                      {page === 'terms'
                        ? paragraph
                            .split(
                              /(سياسة الاستبدال والاسترجاع|سياسة الاسترجاع|سياسة الخصوصية)/g,
                            )
                            .map((part, k) =>
                              k % 2 ? (
                                <Text
                                  key={k}
                                  accessibilityRole="link"
                                  style={{
                                    color: Palette.primaryText,
                                    textDecorationLine: 'underline',
                                  }}
                                  onPress={() =>
                                    navigation.navigate(
                                      part === 'سياسة الخصوصية'
                                        ? 'PrivacyPolicy'
                                        : 'ReturnsPolicy',
                                    )
                                  }>
                                  {part}
                                </Text>
                              ) : (
                                part
                              ),
                            )
                        : paragraph}
                    </Text>
                  ))}
                  {inline && section.title === 'كيف تقدم الطلب؟' && contact}
                </View>
              ))
            )}
            {!!document.closing && (
              <Text selectable style={[styles.paragraph, styles.section]}>
                {document.closing}
              </Text>
            )}
          </View>
          <View style={!inline && styles.links}>
            {page === 'terms' && (
              <>
                <Pressable
                  accessibilityRole="link"
                  style={styles.link}
                  onPress={() => navigation.navigate('PrivacyPolicy')}>
                  <Text style={styles.linkText}>
                    {bundledPublicContent('privacy').title}
                  </Text>
                </Pressable>
                <Pressable
                  accessibilityRole="link"
                  style={styles.link}
                  onPress={() => navigation.navigate('ReturnsPolicy')}>
                  <Text style={styles.linkText}>
                    {bundledPublicContent('returns').title}
                  </Text>
                </Pressable>
              </>
            )}
            {page === 'privacy' && (
              <Pressable
                accessibilityRole="link"
                style={styles.link}
                onPress={() =>
                  void openExternalUrlOnce(accountDeletionUrl).catch(() =>
                    Alert.alert(
                      'تعذّر فتح الصفحة',
                      'اطلب حذف الحساب عبر الدعم',
                    ),
                  )
                }>
                <Text style={styles.linkText}>حذف الحساب</Text>
              </Pressable>
            )}
            {!inline && contact}
          </View>
        </ResponsiveFrame>
      </Content>
    </Container>
  );
}

const styles = StyleSheet.create({
  frame: {maxWidth: 720, paddingBottom: Spacing.section},
  article: {paddingTop: Spacing.xl},
  updated: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textFaint,
    marginBottom: Spacing.lg,
  },
  heading: {...Type.section, ...textDirection, color: Palette.text},
  paragraph: {
    ...Type.body,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: Spacing.md,
  },
  section: {marginTop: Spacing.xxl},
  links: {
    marginTop: Spacing.xl,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.line,
  },
  link: {minHeight: 48, justifyContent: 'center', paddingVertical: Spacing.sm},
  linkText: {...Type.bodyStrong, ...textDirection, color: Palette.primaryText},
});
