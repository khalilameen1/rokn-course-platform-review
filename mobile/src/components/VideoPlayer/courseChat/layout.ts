export function courseChatViewportLayout(
  viewportHeight: number,
  topInset: number,
) {
  // The measured dialog is already adjusted for the keyboard.
  const height = Math.max(0, viewportHeight - topInset - 8);
  return {
    compact: height < 320,
    inputMaxHeight: Math.max(48, Math.min(110, height * 0.25)),
  };
}
