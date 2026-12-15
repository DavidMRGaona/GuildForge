import { venueDayKey } from '@/utils/datetime';

export const today = (): string => venueDayKey(new Date());
