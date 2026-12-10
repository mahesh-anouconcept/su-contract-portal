// k6 load-test OUTLINE. Run on the owner's Mac against STAGING only, never production.
//   k6 run -e BASE_URL=https://staging.example.com tests/load/checkout.k6.js
// Staging uses Stripe test mode and synthetic data. Fill in the TODO steps when the screens exist.
import http from 'k6/http';
import { check, sleep } from 'k6';

export const options = {
  // Expected peak plus margin. Set the real numbers before the run.
  stages: [
    { duration: '2m', target: 20 },
    { duration: '5m', target: 50 },
    { duration: '1m', target: 0 },
  ],
  // Pass bars, set BEFORE the run.
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<2000'],
  },
};

const BASE = __ENV.BASE_URL;

export default function () {
  // 1. Sign in as a synthetic client user (TODO: session login + CSRF token).
  // 2. Browse the catalogue.
  const browse = http.get(`${BASE}/up`); // TODO: replace with the catalogue URL
  check(browse, { 'browse ok': (r) => r.status === 200 });
  // 3. Add to cart (TODO).
  // 4. Checkout with a Stripe test card (TODO).
  sleep(1);
}
