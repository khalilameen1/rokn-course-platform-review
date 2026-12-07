import {Alert} from 'react-native';
import {publicContactUrl} from './publicLinks';

export async function openPublicContact() {
  try {
    // The system also recognises /contact as an app link. Open the website explicitly.
    const {openBrowserAsync} = await import('expo-web-browser');
    await openBrowserAsync(publicContactUrl);
  } catch {
    Alert.alert('تعذّر فتح صفحة التواصل', publicContactUrl);
  }
}
