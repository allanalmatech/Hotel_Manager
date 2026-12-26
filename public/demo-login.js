'use strict';

const loginForm = document.getElementById('login-form');
const feedback = document.getElementById('demo-feedback');

for (const button of document.querySelectorAll('[data-demo-user]')) {
    button.addEventListener('click', () => {
        loginForm.elements.namedItem('username').value = button.dataset.demoUser;
        loginForm.elements.namedItem('password').value = button.dataset.demoPassword;
        feedback.textContent = 'Demo credentials filled. Select Sign in to continue.';
        loginForm.querySelector('button').focus();
    });
}
