import {
  isAccountChangedDuringRequest,
  ACCOUNT_CHANGED_DURING_REQUEST,
} from '../services/accountSessionErrors';
import {useController, useForm} from 'react-hook-form';
import {truncateToCodePointLimit} from '../utils/unicodeText';
import {useIsFocused, useNavigation} from '@react-navigation/native';
import type {RootNavigation} from '../navigation/types';
import React, {useEffect, useMemo, useRef, useState} from 'react';
import {
  ActivityIndicator,
  Alert,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../components/ui/RasterImage';
import {useDispatch, useSelector} from 'react-redux';
import Button from '../components/touchables/Button';
import {Container, Content} from '../components/containers/Containers';
import {ResponsiveFrame, StatusView} from '../components/ui/PremiumUI';
import HeaderWithBack from '../components/view/HeaderWithBack';
import {
  AsyncKeys,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  extractApiToken,
  extractUserProfile,
  getItem,
  sessionIdentityKey,
} from '../services/accountStorage';
import {
  Palette,
  Radius,
  Spacing,
  Type,
  textDirection,
} from '../constants/designSystem';
import {saveLoginData} from '../store/reducers/auth';
import {
  peekSecureSession,
  updateSecureSessionForOwner,
} from '../services/secureSession';
import learnerName from '../config/contracts/learner_name.json';
import portfolioText from '../config/contracts/portfolio_text.json';
import {QueryObserver} from '@tanstack/react-query';
import {queryClient} from '../services/query/queryClient';
import {accountProfileQueryOptions} from '../services/query/profileQueries';
import {hasSession, updateProfile} from '../services/roknApi';
import type {RootState} from '../store/store';
import {
  asRecord,
  errorPayload,
  errorStatus,
  learnerErrorMessage,
} from '../utils/errorPayload';
import {useAccountAvatarDraft} from './settings/useAccountAvatarDraft';
import {secureRandomUuid} from '../utils/secureRandom';
import {DefaultAvatar} from '../components/ui/DefaultAvatar';
import {settleWithin} from '../utils/settleWithin';
import {useAppForegroundState} from '../hooks/useAppActiveState';
import {learnerCopy} from '../constants/learnerCopy';

type ProfileFields = {name: string; portfolioHeadline: string};

const sessionFields = (
  user: ReturnType<typeof extractUserProfile>,
): ProfileFields => ({
  name: user.name ?? '',
  portfolioHeadline:
    typeof user.portfolio_headline === 'string' ? user.portfolio_headline : '',
});

const editableFields = ({name, portfolioHeadline}: ProfileFields) => ({
  name,
  portfolioHeadline,
});

export default function EditAccount() {
  const navigation = useNavigation<RootNavigation>();
  const focused = useIsFocused();
  const foreground = useAppForegroundState();
  const dispatch = useDispatch();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const user = extractUserProfile(storedUser);
  const accountToken = extractApiToken(storedUser);
  const hasStoredToken = Boolean(accountToken);
  const identityKey = sessionIdentityKey(storedUser);
  const initial = sessionFields(user);
  const {control, getValues, reset} = useForm({
    defaultValues: hasStoredToken
      ? initial
      : {...initial, portfolioHeadline: ''},
  });
  const nameInput = useController({control, name: 'name'});
  const headlineInput = useController({control, name: 'portfolioHeadline'});
  const name = nameInput.field.value;
  const portfolioHeadline = headlineInput.field.value;
  const nameBlurred = nameInput.fieldState.isTouched;
  const [email, setEmail] = useState(user.email ?? '');
  const storedAvatar = user.avatar || user.profile_image;
  const [avatar, setAvatar] = useState(storedAvatar || '');
  const [failedAvatarUri, setFailedAvatarUri] = useState<string>();
  const [profileRevision, setProfileRevision] = useState(0);
  const [serverSession, setServerSession] = useState<boolean | null>(null);
  const [hydrationState, setHydrationState] = useState<
    'loading' | 'ready' | 'error'
  >('loading');
  const [reloadProfile, setReloadProfile] = useState(0);
  const [saving, setSaving] = useState(false);
  const normalizedName = name.trim().replace(/\s+/g, ' ');
  const normalizedPortfolioHeadline = portfolioHeadline
    .trim()
    .replace(/\s+/g, ' ');
  const validName = Array.from(normalizedName).length >= 2;
  const mountedRef = useRef(true);
  const saveFlightRef = useRef(false);
  const editorVisit = useMemo(
    () => ({identityKey, accountToken, focused}),
    [identityKey, accountToken, focused],
  );
  const editorVisitRef = useRef(editorVisit);
  editorVisitRef.current = editorVisit;
  // A native gallery temporarily backgrounds the app. It owns the editor visit,
  // not this narrower owner of save alerts and navigation.
  const savePresentationVisit = useMemo(
    () => ({editorVisit, foreground}),
    [editorVisit, foreground],
  );
  const savePresentationVisitRef = useRef(savePresentationVisit);
  savePresentationVisitRef.current = savePresentationVisit;
  const identityRef = useRef({identityKey, accountToken});
  const profileRequestRef = useRef<{fingerprint: string; id: string} | null>(
    null,
  );
  const {chooseAvatar, preparingAvatar, isPicking, currentDraft, releaseDraft} =
    useAccountAvatarDraft({
      mountedRef,
      ownsVisit: () =>
        mountedRef.current && editorVisitRef.current === editorVisit,
      canChoose: () =>
        editorVisit.focused &&
        serverSession === true &&
        hydrationState === 'ready' &&
        !saveFlightRef.current,
      onSelect: uri => {
        setAvatar(uri);
        profileRequestRef.current = null;
      },
    });
  const profileBaselineRef = useRef({
    identityKey,
    accountToken,
    ...sessionFields(user),
    avatar: storedAvatar || '',
    profileRevision: Math.max(0, Number(user.profile_revision) || 0),
  });
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
      if (!saveFlightRef.current) {
        releaseDraft(currentDraft());
      }
    };
  }, [currentDraft, releaseDraft]);

  useEffect(() => {
    if (
      identityRef.current.identityKey === identityKey &&
      identityRef.current.accountToken === accountToken
    )
      return;
    identityRef.current = {identityKey, accountToken};
    releaseDraft(currentDraft());
    profileRequestRef.current = null;
    const nextUser = extractUserProfile(storedUser);
    const nextBaseline = {
      identityKey,
      accountToken,
      ...sessionFields(nextUser),
      avatar: nextUser.avatar || nextUser.profile_image || '',
      profileRevision: Math.max(0, Number(nextUser.profile_revision) || 0),
    };
    reset(editableFields(nextBaseline));
    setEmail(nextUser.email ?? '');
    setAvatar(nextBaseline.avatar);
    setProfileRevision(0);
    setServerSession(null);
    profileBaselineRef.current = nextBaseline;
  }, [
    identityKey,
    accountToken,
    storedUser,
    currentDraft,
    releaseDraft,
    reset,
  ]);

  useEffect(() => {
    let active = true;
    let unsubscribe: (() => void) | undefined;
    const readRevision = profileBaselineRef.current.profileRevision;
    void (async () => {
      if (active) setHydrationState('loading');
      if (!hasStoredToken) {
        setServerSession(false);
        setHydrationState('error');
        return;
      }
      const sessionAvailable = await hasSession();
      if (!active) return;
      setServerSession(sessionAvailable);
      if (!sessionAvailable) {
        setHydrationState('error');
        return;
      }
      const boundary = await captureAccountSessionBoundary();
      if (!active) return;
      const observer = new QueryObserver(queryClient, {
        ...accountProfileQueryOptions(boundary.scope),
        enabled: false,
      });
      unsubscribe = observer.subscribe(() => {});
      const result = await observer.refetch({throwOnError: true});
      const profile = result.data;
      if (!profile) return;
      assertAccountSessionBoundary(boundary);
      if (
        !active ||
        profileBaselineRef.current.profileRevision > readRevision
      ) {
        // A newer canonical commit already unlocked this editor. Even an
        // equal-revision GET must not replay over work typed after that commit.
        return;
      }
      profileBaselineRef.current = {
        identityKey,
        accountToken,
        ...editableFields(profile),
        avatar: profile.avatar || '',
        profileRevision: profile.profileRevision,
      };
      reset(editableFields(profile));
      setEmail(profile.email);
      setAvatar(profile.avatar || '');
      setProfileRevision(profile.profileRevision);
      setHydrationState('ready');
    })().catch(() => {
      if (active && profileBaselineRef.current.profileRevision <= readRevision)
        setHydrationState('error');
    });
    return () => {
      active = false;
      unsubscribe?.();
    };
  }, [hasStoredToken, identityKey, accountToken, reloadProfile, reset]);

  useEffect(() => {
    const baseline = profileBaselineRef.current;
    const current = peekSecureSession();
    const sharedProfile = extractUserProfile(storedUser);
    const committedRevision = Math.max(
      0,
      Number(sharedProfile.profile_revision) || 0,
    );
    if (
      baseline.identityKey !== identityKey ||
      baseline.accountToken !== accountToken ||
      committedRevision <= baseline.profileRevision ||
      !current.ready ||
      sessionIdentityKey(current.session) !== identityKey ||
      extractApiToken(current.session) !== accountToken
    )
      return;
    const committedUser = extractUserProfile(current.session);
    if (Number(committedUser.profile_revision) !== committedRevision) return;
    const next = {
      identityKey,
      accountToken,
      ...sessionFields(committedUser),
      avatar: committedUser.avatar || committedUser.profile_image || '',
      profileRevision: committedRevision,
    };
    // Follow the existing committed account snapshot, not a second profile
    // cache. Merge only untouched fields; a reopened editor may hold new work.
    const draft = getValues();
    reset(
      {
        name: draft.name === baseline.name ? next.name : draft.name,
        portfolioHeadline:
          draft.portfolioHeadline === baseline.portfolioHeadline
            ? next.portfolioHeadline
            : draft.portfolioHeadline,
      },
      {keepTouched: true},
    );
    if (!currentDraft()) setAvatar(next.avatar);
    setEmail(committedUser.email ?? '');
    setProfileRevision(next.profileRevision);
    profileBaselineRef.current = next;
    setServerSession(true);
    setHydrationState('ready');
  }, [storedUser, identityKey, accountToken, currentDraft, getValues, reset]);

  const baseline = profileBaselineRef.current;
  const save = async () => {
    const currentSession = peekSecureSession();
    if (
      !mountedRef.current ||
      !editorVisit.focused ||
      !foreground ||
      editorVisitRef.current !== editorVisit ||
      savePresentationVisitRef.current !== savePresentationVisit ||
      !currentSession.ready ||
      sessionIdentityKey(currentSession.session) !== identityKey ||
      extractApiToken(currentSession.session) !== accountToken ||
      serverSession !== true ||
      hydrationState !== 'ready' ||
      !validName ||
      isPicking() ||
      saveFlightRef.current
    )
      return;
    const selectedAvatar = currentDraft();
    saveFlightRef.current = true;
    setSaving(true);
    const ownsPresentation = () =>
      mountedRef.current &&
      savePresentationVisitRef.current === savePresentationVisit;
    const sameEditorAccount = () =>
      mountedRef.current &&
      editorVisitRef.current.identityKey === identityKey &&
      editorVisitRef.current.accountToken === accountToken;
    let remoteProfileSaved = false;
    let sessionAtStart: unknown;
    let savedFields = {
      name: normalizedName,
      portfolioHeadline: normalizedPortfolioHeadline,
    };
    let remoteAvatar = storedAvatar;
    let remoteProfileRevision = profileRevision;
    // Saving is an accepted account intent, not a disposable focus effect.
    // Settling its canonical form is safe while controls remain flight-locked;
    // navigation and alerts still belong only to the originating focus visit.
    const applyCommittedForm = () => {
      if (!sameEditorAccount()) return;
      profileBaselineRef.current = {
        identityKey,
        accountToken,
        ...savedFields,
        avatar: remoteAvatar || '',
        profileRevision: remoteProfileRevision,
      };
      reset(savedFields);
      setAvatar(remoteAvatar || '');
      setProfileRevision(remoteProfileRevision);
    };
    try {
      const accountBoundary = await captureAccountSessionBoundary();
      sessionAtStart = await getItem(AsyncKeys.USER_DATA);
      assertAccountSessionBoundary(accountBoundary);
      if (
        sessionIdentityKey(sessionAtStart) !== identityKey ||
        extractApiToken(sessionAtStart) !== accountToken
      )
        throw new Error(ACCOUNT_CHANGED_DURING_REQUEST);
      const ownerAtStart = extractUserProfile(sessionAtStart);
      const expectedOwner = String(
        ownerAtStart.id ?? ownerAtStart.user_id ?? '',
      ).trim();
      if (!expectedOwner) {
        throw new Error('PROFILE_SESSION_OWNER_UNAVAILABLE');
      }
      if (serverSession) {
        assertAccountSessionBoundary(accountBoundary);
        const requestFingerprint = JSON.stringify([
          normalizedName,
          normalizedPortfolioHeadline,
          selectedAvatar?.uri || '',
          selectedAvatar?.size || 0,
          profileRevision,
        ]);
        if (profileRequestRef.current?.fingerprint !== requestFingerprint) {
          profileRequestRef.current = {
            fingerprint: requestFingerprint,
            id: secureRandomUuid(),
          };
        }
        const profile = await updateProfile(
          {
            name: normalizedName,
            avatar: selectedAvatar,
            portfolioHeadline: normalizedPortfolioHeadline,
            clientRequestId: profileRequestRef.current.id,
            expectedProfileRevision: profileRevision,
          },
          accountBoundary,
        );
        assertAccountSessionBoundary(accountBoundary);
        if (selectedAvatar && !profile.avatar) {
          throw new Error('PROFILE_AVATAR_NOT_PERSISTED');
        }
        savedFields = editableFields(profile);
        remoteAvatar = profile.avatar || remoteAvatar;
        remoteProfileRevision = profile.profileRevision;
        remoteProfileSaved = true;
      }
      assertAccountSessionBoundary(accountBoundary);
      const sessionWrite = updateSecureSessionForOwner(
        expectedOwner,
        activeSession => {
          assertAccountSessionBoundary(accountBoundary);
          const activeRecord = asRecord(activeSession) ?? {};
          const activeUser = extractUserProfile(activeSession);
          return {
            ...activeRecord,
            user: {
              ...activeUser,
              name: savedFields.name,
              portfolio_headline: savedFields.portfolioHeadline,
              avatar: remoteAvatar,
              profile_image: remoteAvatar,
              image: remoteAvatar,
              profile_revision: remoteProfileRevision,
            },
          };
        },
      );
      // The server has committed. A slow local mirror must not hold the form
      // indefinitely; its real session mutation still retains queue ownership.
      const persisted = await settleWithin(
        sessionWrite.then(() => true),
        false,
      );
      const current = peekSecureSession();
      if (
        !current.ready ||
        sessionIdentityKey(current.session) !==
          sessionIdentityKey(sessionAtStart) ||
        extractApiToken(current.session) !== extractApiToken(sessionAtStart)
      )
        return;
      if (!persisted) throw new Error('PROFILE_SESSION_CACHE_UNAVAILABLE');
      // The mirror advances the epoch itself. Use the current committed
      // snapshot, never the pre-write boundary or a superseded profile result.
      dispatch(saveLoginData(current.session));
      profileRequestRef.current = null;
      releaseDraft(selectedAvatar);
      applyCommittedForm();
      if (ownsPresentation()) {
        navigation.goBack();
      }
    } catch (error: unknown) {
      if (isAccountChangedDuringRequest(error)) {
        return;
      }
      const current = peekSecureSession();
      if (
        sessionAtStart &&
        (sessionIdentityKey(current.session) !==
          sessionIdentityKey(sessionAtStart) ||
          extractApiToken(current.session) !== extractApiToken(sessionAtStart))
      )
        return;
      if (remoteProfileSaved) {
        profileRequestRef.current = null;
        releaseDraft(selectedAvatar);
        applyCommittedForm();
        if (sameEditorAccount()) {
          setHydrationState('loading');
          setReloadProfile(value => value + 1);
        }
        if (ownsPresentation())
          Alert.alert('حُفظت التغييرات', 'ستظهر عند فتح الصفحة من جديد');
      } else if (ownsPresentation()) {
        if (
          errorStatus(error) === 422 &&
          asRecord(errorPayload(error).errors)?.profile
        ) {
          Alert.alert(
            'بيانات الحساب اتغيّرت',
            'اعرض آخر نسخة قبل تعديل بياناتك',
            [
              {text: 'إلغاء', style: 'cancel'},
              {
                text: 'عرض آخر نسخة',
                onPress: () => {
                  if (!ownsPresentation()) return;
                  profileRequestRef.current = null;
                  releaseDraft(currentDraft());
                  setHydrationState('loading');
                  setReloadProfile(value => value + 1);
                },
              },
            ],
          );
          return;
        }
        Alert.alert(
          'تعذّر حفظ التغييرات',
          learnerErrorMessage(
            error,
            `لم تكتمل التغييرات\n${learnerCopy.retry}`,
          ),
        );
      }
    } finally {
      saveFlightRef.current = false;
      if (mountedRef.current) {
        setSaving(false);
      } else {
        releaseDraft(currentDraft());
      }
    }
  };

  return (
    <Container noPadding>
      <Content noPadding>
        <ResponsiveFrame style={styles.frame}>
          <HeaderWithBack title="تعديل الحساب" />
          {!hasStoredToken || serverSession === false ? (
            <StatusView
              actionLabel="سجّل الدخول"
              description="بيانات الحساب مرتبطة بطريقة الدخول التي اخترتها"
              onAction={() =>
                navigation.replace('Login', {
                  returnTo: {name: 'EditAccount'},
                })
              }
              state="error"
              title="سجّل الدخول لتعديل حسابك"
            />
          ) : hydrationState === 'loading' || serverSession === null ? (
            <StatusView state="loading" title="جارٍ تحميل بيانات الحساب" />
          ) : hydrationState === 'error' ? (
            <StatusView
              actionLabel="إعادة المحاولة"
              description={learnerCopy.retry}
              onAction={() => setReloadProfile(value => value + 1)}
              state="error"
              title="تعذّر تحديث بيانات الحساب"
            />
          ) : (
            <>
              <View style={styles.avatarArea}>
                <Pressable
                  accessibilityLabel="تغيير صورة الحساب"
                  accessibilityRole="button"
                  accessibilityState={{
                    busy: preparingAvatar,
                    disabled:
                      saving || preparingAvatar || hydrationState !== 'ready',
                  }}
                  disabled={
                    saving || preparingAvatar || hydrationState !== 'ready'
                  }
                  onPress={chooseAvatar}
                  style={({pressed}) => [
                    styles.avatarButton,
                    pressed && styles.avatarPressed,
                  ]}>
                  <View
                    accessibilityElementsHidden
                    importantForAccessibility="no-hide-descendants">
                    {avatar && avatar !== failedAvatarUri ? (
                      <Image
                        onError={() => setFailedAvatarUri(avatar)}
                        source={{uri: avatar}}
                        style={styles.avatar}
                      />
                    ) : (
                      <DefaultAvatar
                        accessibilityLabel="صورة الحساب"
                        size={72}
                      />
                    )}
                  </View>
                  {preparingAvatar ? (
                    <ActivityIndicator
                      accessibilityElementsHidden
                      importantForAccessibility="no"
                      color={Palette.primary}
                      size="small"
                    />
                  ) : null}
                  <Text
                    accessibilityLiveRegion="polite"
                    style={styles.changePhotoLabel}>
                    {preparingAvatar ? 'جارٍ تجهيز الصورة' : 'تغيير الصورة'}
                  </Text>
                </Pressable>
              </View>
              <View style={styles.form}>
                <Text style={styles.label}>الاسم</Text>
                <TextInput
                  onBlur={nameInput.field.onBlur}
                  accessibilityLabel="الاسم"
                  accessibilityHint={
                    !validName &&
                    (nameBlurred ||
                      (Boolean(baseline.name.trim()) && name !== baseline.name))
                      ? 'اكتب اسمك بحرفين على الأقل'
                      : undefined
                  }
                  autoCapitalize="words"
                  editable={!saving}
                  onChangeText={value =>
                    nameInput.field.onChange(
                      truncateToCodePointLimit(value, learnerName.max_length),
                    )
                  }
                  style={[
                    styles.input,
                    !validName &&
                      (nameBlurred ||
                        (Boolean(baseline.name.trim()) &&
                          name !== baseline.name)) && {
                        borderColor: Palette.danger,
                      },
                  ]}
                  value={name}
                />
                {!validName &&
                  (nameBlurred ||
                    (Boolean(baseline.name.trim()) &&
                      name !== baseline.name)) && (
                    <Text
                      accessibilityLiveRegion="polite"
                      style={{
                        ...Type.caption,
                        ...textDirection,
                        color: Palette.danger,
                        marginTop: 4,
                      }}>
                      اكتب اسمك بحرفين على الأقل
                    </Text>
                  )}
                <Text style={styles.label}>
                  المسمّى المهني في ملف أعمالك (اختياري)
                </Text>
                <TextInput
                  accessibilityLabel="المسمّى المهني في ملف أعمالك"
                  editable={!saving}
                  onChangeText={value =>
                    headlineInput.field.onChange(
                      truncateToCodePointLimit(
                        value,
                        portfolioText.headline_max_length,
                      ),
                    )
                  }
                  placeholder="مصمم منتجات رقمية"
                  placeholderTextColor={Palette.textFaint}
                  style={styles.input}
                  value={portfolioHeadline}
                />
              </View>
              <View style={styles.accountSection}>
                <Text style={styles.label}>بريد تسجيل الدخول</Text>
                <View style={[styles.input, styles.readonly]}>
                  <Text selectable style={styles.readonlyText}>
                    {email || 'غير متاح'}
                  </Text>
                </View>
              </View>
              <Button
                disable={
                  saving ||
                  preparingAvatar ||
                  hydrationState !== 'ready' ||
                  !validName
                }
                loader={saving}
                onPress={save}
                title="حفظ"
              />
            </>
          )}
        </ResponsiveFrame>
      </Content>
    </Container>
  );
}

const styles = StyleSheet.create({
  frame: {maxWidth: 680},
  avatarArea: {
    alignItems: 'center',
    paddingTop: Spacing.sm,
    paddingBottom: Spacing.sm,
  },
  avatarButton: {
    minHeight: 90,
    alignItems: 'center',
    justifyContent: 'center',
    gap: 4,
  },
  avatarPressed: {opacity: 0.78},
  avatar: {
    width: 72,
    height: 72,
    borderRadius: 36,
    borderWidth: 2,
    borderColor: Palette.line,
  },
  changePhoto: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.xs,
    minHeight: 48,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
  },
  changePhotoLabel: {...Type.bodyStrong, color: Palette.primaryTintText},
  form: {paddingBottom: Spacing.xl},
  sectionTitle: {
    ...Type.section,
    ...textDirection,
    color: Palette.text,
    marginBottom: Spacing.sm,
  },
  accountSection: {
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.line,
    paddingTop: Spacing.md,
    paddingBottom: Spacing.xl,
  },
  label: {
    ...Type.bodyStrong,
    ...textDirection,
    color: Palette.text,
    marginTop: Spacing.sm,
    marginBottom: Spacing.xs,
  },
  input: {
    ...Type.body,
    ...textDirection,
    color: Palette.text,
    minHeight: 52,
    borderRadius: Radius.md,
    backgroundColor: Palette.surface,
    borderWidth: 1,
    borderColor: Palette.line,
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
  },
  hint: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textFaint,
    marginTop: Spacing.xs,
  },
  readonly: {
    minHeight: 28,
    paddingVertical: 0,
    justifyContent: 'center',
    backgroundColor: 'transparent',
    borderWidth: 0,
    paddingHorizontal: 0,
  },
  readonlyText: {
    ...Type.body,
    direction: 'ltr',
    writingDirection: 'ltr',
    textAlign: 'right',
    color: Palette.textMuted,
  },
});
