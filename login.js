// ================= FORM NAVIGATION =================
const loginBtn = document.querySelector("#login-btn");
const registerBtn = document.querySelector("#register-btn");
const forgotBtn = document.querySelector("#forgot-btn");
const loginIconBtn = document.querySelector("#login-icon-btn");
const registerIconBtn = document.querySelector("#register-icon-btn");
const forgotLoginIconBtn = document.querySelector("#forgot-login-icon-btn");
const backToLoginBtn = document.querySelector("#back-to-login-btn");
const forgotRegisterBtn = document.querySelector("#forgot-register-btn");

const loginForm = document.querySelector(".login-container");
const registerForm = document.querySelector(".register-container");
const forgotForm = document.querySelector(".forgot-container");
const fluid = document.querySelector("#fluid");

function viewLogin(){
    loginForm.style.left = 0;
    registerForm.style.left = "100%";
    forgotForm.style.left = "100%";
    loginForm.style.opacity = 1;
    registerForm.style.opacity = 0;
    forgotForm.style.opacity = 0;
    loginForm.classList.add("active");
    registerForm.classList.remove("active");
    forgotForm.classList.remove("active");
    fluid.classList.add("fluid-animate");
}

function viewRegister () {
    loginForm.style.left = "-100%";
    registerForm.style.left = "0";
    forgotForm.style.left = "100%";
    loginForm.style.opacity = 0;
    registerForm.style.opacity = 1;
    forgotForm.style.opacity = 0;
    loginForm.classList.remove("active");
    registerForm.classList.add("active");
    forgotForm.classList.remove("active");
    fluid.classList.add("fluid-animate");
}

function viewForgot () {
    loginForm.style.left = "-100%";
    registerForm.style.left = "100%";
    forgotForm.style.left = "0";
    loginForm.style.opacity = 0;
    registerForm.style.opacity = 0;
    forgotForm.style.opacity = 1;
    loginForm.classList.remove("active");
    registerForm.classList.remove("active");
    forgotForm.classList.add("active");
    fluid.classList.add("fluid-animate");
}

registerBtn.addEventListener('click', viewRegister);
loginBtn.addEventListener('click', viewLogin);
forgotBtn.addEventListener('click', viewForgot);
registerIconBtn.addEventListener('click', viewRegister);
loginIconBtn.addEventListener('click', viewLogin);
forgotLoginIconBtn.addEventListener('click', viewLogin);
backToLoginBtn.addEventListener('click', viewLogin);
forgotRegisterBtn.addEventListener('click', viewRegister);

fluid.addEventListener('animationend', () => {
    fluid.classList.remove("fluid-animate");
});

loginForm.classList.add("active");


// ================= HELPER: Process PHP Response =================
function processResponse(data, onSuccess, onError) {
    data = data.trim();
    
    // Check for SUCCESS markers
    if (data.startsWith("SUCCESS_LOGIN|")) {
        const parts = data.split("|");
        onSuccess({ type: 'login', redirectURL: parts[1], welcomeMsg: parts[2] });
        return;
    }
    if (data.startsWith("SUCCESS_REGISTER|")) {
        const email = decodeURIComponent(data.replace("SUCCESS_REGISTER|", ""));
        onSuccess({ type: 'register', email: email });
        return;
    }
    if (data.startsWith("SUCCESS_VERIFY")) {
        onSuccess({ type: 'verify' });
        return;
    }
    if (data.startsWith("SUCCESS_FORGOT|")) {
        const email = decodeURIComponent(data.replace("SUCCESS_FORGOT|", ""));
        onSuccess({ type: 'forgot', email: email });
        return;
    }
    if (data.startsWith("SUCCESS_RESET")) {
        onSuccess({ type: 'reset' });
        return;
    }
    
    // Else — may error (script with showNotification)
    const temp = document.createElement('div');
    temp.innerHTML = data;
    const scripts = temp.querySelectorAll('script');
    if (scripts.length > 0) {
        eval(scripts[0].textContent);
    } else if (onError) {
        onError();
    }
}


// ================= SIGN IN =================
const signInBtn = document.querySelector("#signInBtn");
if (signInBtn) {
    signInBtn.addEventListener("click", () => {
        const email = document.querySelector("#email").value.trim();
        const password = document.querySelector("#password").value;

        // Validation — NOTIF LANG, walang loading
        if (!email || !password) { 
            showNotification('warning', 'Missing Fields', 'Please enter your email and password.');
            return; 
        }

        const fd = new FormData();
        fd.append("email", email);
        fd.append("password", password);

        // Show LOADING habang nag-proseso
        showNotification('loading', 'Signing In...', 'Please wait while we verify your credentials.');

        fetch("login.php", { method: "POST", body: fd })
            .then(res => res.text())
            .then(data => {
                processResponse(data,
                    // SUCCESS handler
                    (info) => {
                        // Loading pa rin — tapos mag-redirect
                        showNotification('loading', 'Success!', 'Redirecting to your dashboard...');
                        
                        setTimeout(() => {
                            window.location.href = info.redirectURL;
                        }, 1200);
                    },
                    // ERROR handler
                    () => {
                        closeNotification();
                    }
                );
            })
            .catch(err => { 
                console.error(err); 
                showNotification('error', 'Connection Error', 'Please check your internet and try again.'); 
            });
    });
}

// ================= SHOW / HIDE PASSWORD =================
document.querySelectorAll('.toggle-password').forEach(icon => {
    icon.addEventListener('click', function() {
        const targetId = this.dataset.target;
        const input = document.getElementById(targetId);

        if (input.type === 'password') {
            input.type = 'text';
            this.classList.remove('bx-show');
            this.classList.add('bx-hide');
        } else {
            input.type = 'password';
            this.classList.remove('bx-hide');
            this.classList.add('bx-show');
        }
    });
});


// ================= SIGN UP =================
const signUpBtn = document.querySelector("#signUpBtn");
if (signUpBtn) {
    signUpBtn.addEventListener("click", () => {
        const username = document.querySelector("#user").value.trim();
        const email    = document.querySelector("#reg-email").value.trim();
        const password = document.querySelector("#reg-password").value;
        const address  = document.querySelector("#reg-address").value;

        // Validation — NOTIF LANG
        if (!username || !email || !password || !address) {
            showNotification('warning', 'Missing Fields', 'Please fill in all fields.');
            return;
        }

        const fd = new FormData();
        fd.append("username", username);
        fd.append("email", email);
        fd.append("password", password);
        fd.append("address", address);

        signUpBtn.disabled = true;
        signUpBtn.style.opacity = "0.6";

        // Show LOADING habang nagpapadala ng email
        showNotification('loading', 'Creating Account...', 'Sending verification code to your Gmail. Please wait.');

        fetch("register.php", { method: "POST", body: fd })
            .then(res => res.text())
            .then(data => {
                signUpBtn.disabled = false;
                signUpBtn.style.opacity = "1";

                processResponse(data,
                    // SUCCESS
                    (info) => {
                        localStorage.setItem('pending_verification_email', info.email);
                        
                        // SUCCESS NOTIF — may button
                        showNotification('success', 'Account Created!', 
                            'We sent a 6-digit code to ' + info.email + '. Please check your Gmail (and Spam folder).',
                            {
                                buttons: [
                                    { 
                                        text: 'Go to Verification', 
                                        type: 'primary', 
                                        action: () => {
                                            window.location.href = "verify.html?email=" + encodeURIComponent(info.email);
                                        }
                                    }
                                ]
                            }
                        );

                        // Auto-redirect after 4 seconds
                        setTimeout(() => {
                            window.location.href = "verify.html?email=" + encodeURIComponent(info.email);
                        }, 4000);
                    },
                    // ERROR
                    () => {
                        closeNotification();
                    }
                );
            })
            .catch(err => {
                signUpBtn.disabled = false;
                signUpBtn.style.opacity = "1";
                console.error(err);
                showNotification('error', 'Connection Error', 'Please check your internet and try again.');
            });
    });
}


// ================= FORGOT PASSWORD =================
const forgotSubmit = document.querySelector("#forgotSubmit");
if (forgotSubmit) {
    forgotSubmit.addEventListener("click", () => {
        const email = document.querySelector("#forgot-email").value.trim();
        
        if (!email) { 
            showNotification('warning', 'Missing Email', 'Please enter your email.');
            return; 
        }

        const fd = new FormData();
        fd.append("email", email);

        // Show LOADING habang nagpapadala ng email
        showNotification('loading', 'Sending Reset Code...', 'Please wait while we send the code to your Gmail.');

        fetch("forgot_password.php", { method: "POST", body: fd })
            .then(res => res.text())
            .then(data => {
                processResponse(data,
                    // SUCCESS
                    (info) => {
                        showNotification('success', 'Reset Code Sent!', 
                            'We sent a 6-digit reset code to ' + info.email + '. Please check your Gmail.',
                            {
                                buttons: [
                                    { 
                                        text: 'Enter Reset Code', 
                                        type: 'primary', 
                                        action: () => {
                                            window.location.href = "reset_password.html?email=" + encodeURIComponent(info.email);
                                        }
                                    }
                                ]
                            }
                        );

                        setTimeout(() => {
                            window.location.href = "reset_password.html?email=" + encodeURIComponent(info.email);
                        }, 4000);
                    },
                    // ERROR
                    () => {
                        closeNotification();
                    }
                );
            })
            .catch(err => { 
                console.error(err); 
                showNotification('error', 'Connection Error', 'Please try again.'); 
            });
    });
}