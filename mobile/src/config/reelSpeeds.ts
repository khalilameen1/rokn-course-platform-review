import playbackSpeeds from './contracts/playback_speeds.json';

export const reelSpeeds = playbackSpeeds.filter(speed => speed >= 1);
