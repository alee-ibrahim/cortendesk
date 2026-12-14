import { describe, expect, it } from 'vitest';
import { preferWebRtcFor } from './common';

// WebRTC is preferred over the relay only when the page has a TURN server.
describe('preferWebRtcFor', () => {
  it('is on with a TURN or TURNS server', () => {
    expect(preferWebRtcFor([{ urls: 'stun:stun.example.com' }, { urls: 'turn:turn.example.com:3478' }], '')).toBe(true);
    expect(preferWebRtcFor([{ urls: 'turns:turn.example.com:443' }], '?id=1')).toBe(true);
  });

  it('is off with STUN only (share links, no TURN key)', () => {
    expect(preferWebRtcFor([{ urls: 'stun:stun.example.com' }], '')).toBe(false);
    expect(preferWebRtcFor([], '')).toBe(false);
  });

  it('?rtcprefer=off turns it off', () => {
    expect(preferWebRtcFor([{ urls: 'turn:turn.example.com:3478' }], '?id=1&rtcprefer=off')).toBe(false);
  });
});
