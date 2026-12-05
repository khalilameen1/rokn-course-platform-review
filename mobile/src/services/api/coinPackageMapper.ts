import {z} from 'zod';
import {
  DISTRIBUTION_CHANNEL,
  type DistributionChannel,
} from '../../constants/distribution';
import {resourceList} from './responseDecoding';

export type CoinPackage = {
  id: string;
  coins: number;
  price: number;
  label: string;
  displayPrice?: string;
  currency?: string;
  storeProductIds?: {
    google?: string;
    apple?: string;
  };
};

const numeric = z
  .union([z.number(), z.string().trim().min(1)])
  .pipe(z.coerce.number());
const priceSchema = numeric.pipe(z.number().positive());
const text = z.string().trim().nullish();
const coinPackage = z.object({
  id: z
    .union([z.number(), z.string()])
    .transform(String)
    .pipe(
      z
        .string()
        .trim()
        .regex(/^\d+$/),
    )
    .refine(id => Number.isSafeInteger(Number(id)) && Number(id) > 0),
  coins: numeric.pipe(z.int().positive()),
  name_ar: text,
  name_en: text,
  name: text,
  direct_price: z.unknown(),
  price: z.unknown(),
  channels: z.object({
    direct: z.unknown(),
    google: z.unknown(),
    apple: z.unknown(),
  }),
  store_products: z.object({google: text, apple: text}).nullish(),
});

export const mapCoinPackages = (
  value: unknown,
  invalidContractCode: string,
  channel: DistributionChannel = DISTRIBUTION_CHANNEL,
): CoinPackage[] => {
  const parsed = z.array(coinPackage).safeParse(resourceList(value));
  if (!parsed.success) throw new Error(invalidContractCode);

  const result: CoinPackage[] = [];
  const seen = new Set<string>();
  const store =
    channel === 'play' ? 'google' : channel === 'appstore' ? 'apple' : 'direct';
  for (const item of parsed.data) {
    const label = item.name_ar || item.name_en || item.name;
    const enabled = item.channels[store];
    if (!label || typeof enabled !== 'boolean' || seen.has(item.id)) {
      throw new Error(invalidContractCode);
    }
    seen.add(item.id);
    if (!enabled) continue;
    const price = priceSchema.safeParse(
      store === 'direct' ? item.direct_price : item.price,
    );
    if (
      !price.success ||
      (store !== 'direct' && !item.store_products?.[store])
    ) {
      throw new Error(invalidContractCode);
    }
    result.push({
      id: item.id,
      coins: item.coins,
      label,
      price: price.data,
      storeProductIds: {
        google: item.store_products?.google || undefined,
        apple: item.store_products?.apple || undefined,
      },
    });
  }
  return result;
};
