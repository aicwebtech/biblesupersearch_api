const tpl = `
    <v-chip
        :color="disabled ? 'grey-darken-1' : (value ? trueColor : falseColor)"
        :variant='value ? trueVariant : falseVariant'
        :ripple='!disabled'
        :aria-disabled='disabled ? "true" : null'
        :style="disabled ? disabledStyle : null"
        :text="value ? trueText : falseText"
        v-on="disabled ? {} : {click: emitClick}"
    />
`;

export default {
    template: tpl,

    emits: ['click-true', 'click-false'],

    props: {
        value: {
            type: Boolean,
        },
        trueColor: {
            type: String,
            default: 'success',
        },
        falseColor: {
            type: String,
            default: 'error',
        },
        trueVariant: {
            type: String,
            default: 'flat',
        },
        falseVariant: {
            type: String,
            default: 'tonal',
        },
        trueText: {
            type: String,
            default: 'Yes',
        },
        falseText: {
            type: String,
            default: 'No',
        },
        /** Greys the chip out and stops it emitting clicks */
        disabled: {
            type: Boolean,
            default: false,
        },
    },
    data() {
        return {
            /**
             * Not Vuetify's own disabled state: that fades the chip to near-invisible.  Greyed, but
             * still readable, and unclickable via emitClick().
             */
            disabledStyle: {
                cursor: 'not-allowed',
                opacity: 0.85,
            },
        };
    },
    methods: {
        emitClick(event) {
            if(this.disabled) {
                return;
            }

            var emitEvent = this.value ? 'click-true' : 'click-false';
            this.$emit(emitEvent, event);
        },
    }
}

