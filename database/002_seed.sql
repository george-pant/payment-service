-- Fixed merchant API keys for the assignment; the database stores their SHA-256 hashes.
-- Merchant_A: epk_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
-- Merchant_B: epk_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
-- The configured currency must match the merchant sandbox account currency.
BEGIN;

INSERT INTO public.psp_providers (id, code, name) OVERRIDING SYSTEM VALUE VALUES
    (1, 'stripe', 'Stripe'),
    (2, 'authorize_net', 'Authorize.net');

INSERT INTO public.merchants (id, uuid, name, provider_id, email, api_key_hash, created_at) OVERRIDING SYSTEM VALUE VALUES
    (1, '00000000-0000-0000-0000-000000000001', 'Merchant_A', 1,
     'gpad2011@hotmail.com', 'fef66088b4a9c1ff76020ec709cf1ac459e24c95c8d2fb62f6aa664d3d41978f', '2026-01-01T00:00:00Z'),
    (2, '00000000-0000-0000-0000-000000000002', 'Merchant_B', 2,
     'giwrgos.pantoulas@gmail.com', 'f2f85a4879d2488f3a7fd2e7dd08bce63652d39d94d32b9a08fbc0410fb028d2', '2026-01-01T00:00:00Z');

INSERT INTO public.merchant_psp_configs
    (id, uuid, merchant_id, provider_id, currency, created_at) OVERRIDING SYSTEM VALUE VALUES
    (1, '10000000-0000-0000-0000-000000000001', 1, 1, 'EUR',
     '2026-01-01T00:00:00Z'),
    (2, '10000000-0000-0000-0000-000000000002', 1, 2, 'EUR',
     '2026-01-01T00:00:00Z'),
    (3, '10000000-0000-0000-0000-000000000003', 2, 2, 'EUR',
     '2026-01-01T00:00:00Z'),
    (4, '10000000-0000-0000-0000-000000000004', 2, 1, 'EUR',
     '2026-01-01T00:00:00Z');

-- Explicit seed IDs do not advance identity sequences.
ALTER TABLE public.psp_providers ALTER COLUMN id RESTART WITH 3;
ALTER TABLE public.merchants ALTER COLUMN id RESTART WITH 3;
ALTER TABLE public.merchant_psp_configs ALTER COLUMN id RESTART WITH 5;

COMMIT;
