import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BaseButton from '@/components/ui/BaseButton.vue';
import { buttonClasses, type ButtonSize, type ButtonVariant } from '../buttonClasses';

const variants: ButtonVariant[] = ['primary', 'secondary', 'danger', 'ghost', 'outline'];
const sizes: ButtonSize[] = ['sm', 'md', 'lg'];

describe('buttonClasses', () => {
    // A module link drawn with these classes must look exactly like the core's button (core#893)
    it.each(variants.flatMap((variant) => sizes.map((size) => [variant, size] as const)))(
        'gives a %s %s link the classes of BaseButton',
        (variant, size) => {
            const button = mount(BaseButton, { props: { variant, size } });

            expect(buttonClasses({ variant, size }).split(' ').sort()).toEqual(
                [...button.classes()].sort()
            );
        }
    );

    it('draws a primary medium button by default', () => {
        expect(buttonClasses()).toBe(buttonClasses({ variant: 'primary', size: 'md' }));
    });

    it('takes the whole width only when asked', () => {
        expect(buttonClasses({ variant: 'outline' }).split(' ')).not.toContain('w-full');
        expect(buttonClasses({ variant: 'outline', block: true }).split(' ')).toContain('w-full');
    });
});
