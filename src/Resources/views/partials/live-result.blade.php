@pushOnce('scripts')
    <script
        type="text/x-template"
        id="v-masterdata-live-result-template"
    >
        <div>
            <slot></slot>

            <component
                :is="view"
                v-if="view"
            />

            <slot
                name="result"
                v-else
            ></slot>
        </div>
    </script>

    <script type="module">
        app.component('v-masterdata-live-result', {
            template: '#v-masterdata-live-result-template',

            props: {
                formId: {
                    type: String,
                    required: true,
                },
            },

            data() {
                return {
                    view: null,
                };
            },

            mounted() {
                this.$emitter.on('masterdata-live-submit', this.onSubmit);

                window.addEventListener('popstate', this.onPopState);
            },

            beforeUnmount() {
                this.$emitter.off('masterdata-live-submit', this.onSubmit);

                window.removeEventListener('popstate', this.onPopState);
            },

            methods: {
                onSubmit(form) {
                    if (form.id !== this.formId) {
                        return;
                    }

                    const params = new URLSearchParams(new FormData(form));

                    const buttons = form.querySelectorAll('button[type="submit"], button:not([type])');

                    buttons.forEach((button) => button.disabled = true);

                    this.$axios.get(form.action, {
                        params,
                        responseType: 'text',
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        transformResponse: (data) => data,
                    })
                        .then(({ data }) => {
                            this.view = { template: '<div>' + data + '</div>' };

                            history.pushState({}, '', form.action + '?' + params.toString());
                        })
                        .catch((error) => {
                            const errors = error.response?.status === 422 ? JSON.parse(error.response.data || '{}') : {};

                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: errors.message ?? @json(trans('admin::app.components.form.ajax-error')),
                            });
                        })
                        .finally(() => buttons.forEach((button) => button.disabled = false));
                },

                onPopState() {
                    window.location.reload();
                },
            },
        });
    </script>
@endPushOnce
