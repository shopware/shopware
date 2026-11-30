import CompanyNameFieldsPlugin from 'src/plugin/forms/company-name-fields.plugin';
import FormValidation from 'src/helper/form-validation.helper';

describe('CompanyNameFieldsPlugin', () => {
    let wrapper;
    let select;

    const buildDom = (selectedAccountType = 'private') => {
        document.body.innerHTML = `
            <form action="/register" method="post">
                <select id="accountType" name="accountType">
                    <option value="private">Private</option>
                    <option value="business">Business</option>
                </select>

                <div class="row g-2" data-company-name-fields="true">
                    <label for="firstName">First name<span class="form-required-label" aria-hidden="true"> *</span></label>
                    <input id="firstName" name="firstName" data-validation="required" aria-required="true">

                    <label for="lastName">Last name<span class="form-required-label" aria-hidden="true"> *</span></label>
                    <input id="lastName" name="lastName" data-validation="required" aria-required="true">
                </div>
            </form>
        `;

        wrapper = document.querySelector('[data-company-name-fields]');
        select = document.querySelector('#accountType');
        select.value = selectedAccountType;
    };

    const createPlugin = ({ required = true } = {}) => new CompanyNameFieldsPlugin(wrapper, {
        accountTypeSelector: '#accountType',
        businessValue: 'business',
        required,
    });

    const selectAccountType = (value) => {
        select.value = value;
        select.dispatchEvent(new Event('change'));
    };

    const firstName = () => document.querySelector('#firstName');

    beforeEach(() => {
        window.validationMessages = {
            required: 'Input should not be empty.',
            email: 'Invalid email address.',
            confirmation: 'Confirmation field does not match.',
            minLength: 'Input is too short.',
            pattern: 'Input does not match the pattern.',
            grecaptcha: 'Captcha validation failed.',
        };

        window.formValidation = new FormValidation();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('keeps the names required for a private account', () => {
        buildDom();
        createPlugin({ required: false });

        expect(firstName().getAttribute('data-validation')).toBe('required');
        expect(firstName().getAttribute('aria-required')).toBe('true');
    });

    it('drops the required rule when a company account is selected', () => {
        buildDom();
        createPlugin({ required: false });

        selectAccountType('business');

        expect(firstName().getAttribute('data-validation')).toBe('');
        expect(firstName().hasAttribute('aria-required')).toBe(false);
        expect(document.querySelectorAll('.form-required-label')).toHaveLength(0);
    });

    it('keeps the required rule when a company account still needs the names', () => {
        buildDom();
        createPlugin({ required: true });

        selectAccountType('business');

        expect(firstName().getAttribute('data-validation')).toBe('required');
        expect(firstName().getAttribute('aria-required')).toBe('true');
    });

    it('restores the required rule when switching back to a private account', () => {
        buildDom();
        createPlugin({ required: false });

        selectAccountType('business');
        selectAccountType('private');

        expect(firstName().getAttribute('data-validation')).toBe('required');
        expect(firstName().getAttribute('aria-required')).toBe('true');
    });

    it('applies the company state when the select is already set to business on load', () => {
        buildDom('business');
        createPlugin({ required: false });

        expect(firstName().getAttribute('data-validation')).toBe('');
        expect(firstName().hasAttribute('aria-required')).toBe(false);
    });

    it('leaves the fields alone when the account type select is not rendered', () => {
        buildDom();
        select.remove();

        createPlugin({ required: false });

        expect(firstName().getAttribute('data-validation')).toBe('required');
        expect(firstName().getAttribute('aria-required')).toBe('true');
    });
});
