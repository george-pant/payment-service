BEGIN;

CREATE TABLE public.psp_providers (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code VARCHAR(64) NOT NULL UNIQUE CHECK (btrim(code) <> ''),
    name TEXT NOT NULL CHECK (btrim(name) <> '')
);

CREATE TABLE public.merchants (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    name TEXT NOT NULL CHECK (btrim(name) <> ''),
    provider_id BIGINT NOT NULL REFERENCES public.psp_providers(id),
    email TEXT NOT NULL UNIQUE CHECK (btrim(email) <> ''),
    api_key_hash VARCHAR(255) NOT NULL UNIQUE CHECK (btrim(api_key_hash) <> ''),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE public.merchant_psp_configs (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    merchant_id BIGINT NOT NULL REFERENCES public.merchants(id),
    provider_id BIGINT NOT NULL REFERENCES public.psp_providers(id),
    currency VARCHAR(3) CHECK (currency ~ '^[A-Z]{3}$'),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (id, merchant_id),
    UNIQUE (merchant_id, provider_id)
);

CREATE INDEX merchant_psp_configs_merchant_idx
    ON public.merchant_psp_configs (merchant_id);

CREATE TABLE public.charges (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    merchant_id BIGINT NOT NULL REFERENCES public.merchants(id),
    merchant_ref VARCHAR(120) NOT NULL CHECK (btrim(merchant_ref) <> ''),
    psp_config_id BIGINT NOT NULL,
    amount BIGINT NOT NULL CHECK (amount > 0),
    currency VARCHAR(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    description TEXT,
    status VARCHAR(16) NOT NULL DEFAULT 'processing'
        CHECK (status IN ('processing', 'succeeded', 'failed', 'unknown')),
    psp_transaction_reference TEXT CHECK (btrim(psp_transaction_reference) <> ''),
    provider_idempotency_key UUID NOT NULL UNIQUE,
    provider_request_ref VARCHAR(20) NOT NULL UNIQUE CHECK (provider_request_ref ~ '^[0-9a-f]{20}$'),
    request_fingerprint VARCHAR(64) CHECK (request_fingerprint ~ '^[0-9a-f]{64}$'),
    failure_reason TEXT,
    failure_details JSONB CHECK (jsonb_typeof(failure_details) = 'object'),
    notification_sent_at TIMESTAMPTZ DEFAULT NULL,
    notification_error TEXT DEFAULT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    FOREIGN KEY (psp_config_id, merchant_id)
        REFERENCES public.merchant_psp_configs (id, merchant_id),
    UNIQUE (merchant_id, merchant_ref),
    UNIQUE (psp_config_id, psp_transaction_reference)
);

CREATE INDEX charges_merchant_created_idx
    ON public.charges (merchant_id, created_at);

CREATE INDEX charges_psp_transaction_reference_idx
    ON public.charges (psp_transaction_reference)
    WHERE psp_transaction_reference IS NOT NULL;

CREATE INDEX charges_psp_config_merchant_idx
    ON public.charges (psp_config_id, merchant_id);

CREATE FUNCTION public.set_charge_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    NEW.updated_at := clock_timestamp();
    RETURN NEW;
END;
$$;

CREATE TRIGGER charges_updated_at
    BEFORE UPDATE ON public.charges
    FOR EACH ROW EXECUTE FUNCTION public.set_charge_updated_at();

COMMIT;
