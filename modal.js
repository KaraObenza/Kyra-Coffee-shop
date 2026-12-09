const modalOverlay = document.getElementById("modalOverlay");
const modalClose = document.getElementById("modalClose");
const modalTitle = document.getElementById("modalTitle");
const modalMessage = document.getElementById("modalMessage");
const modalIcon = document.getElementById("modalIcon");

// All heart icons (wishlist) and cart buttons
const heartIcons = document.querySelectorAll(".product-box .fa-heart");
const cartButtons = document.querySelectorAll(".product-box .cart-btn");

// Also the heart + cart in the header
const headerHeart = document.querySelector("header .fa-heart");
const headerCart = document.querySelector("header .fa-shopping-cart");
const headerUser = document.querySelector("#headerUser");

// Order Now button
const orderNowBtn = document.querySelector("#orderNowBtn");

function openModal(type) {
    if (type === "wishlist") {
        modalIcon.className = "fas fa-heart";
        modalTitle.textContent = "Sign in to save this product";
        modalMessage.textContent = "You need to be signed in to add items to your wishlist.";
    } else if (type === "cart") {
        modalIcon.className = "fas fa-shopping-cart";
        modalTitle.textContent = "Sign in to add to cart";
        modalMessage.textContent = "You need to be signed in to add products to your cart.";
    } else if (type === "order") {
        modalIcon.className = "fas fa-utensils";
        modalTitle.textContent = "Sign in to place your order";
        modalMessage.textContent = "You need to be signed in to order your favorite food and drinks.";
    } else if (type === "account") {
        modalIcon.className = "fas fa-user";
        modalTitle.textContent = "Sign in to your account";
        modalMessage.textContent = "You need to be signed in to view your account and manage your orders.";
    }
    modalOverlay.classList.add("active");
}

function closeModal() {
    modalOverlay.classList.remove("active");
}

// Product heart icons
heartIcons.forEach((icon) => {
    icon.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("wishlist");
    });
});

// Product cart buttons
cartButtons.forEach((btn) => {
    btn.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("cart");
    });
});

// Header icons
if (headerHeart) {
    headerHeart.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("wishlist");
    });
}
if (headerCart) {
    headerCart.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("cart");
    });
}
if (headerUser) {
    headerUser.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("account");
    });
}

// Order Now button
if (orderNowBtn) {
    orderNowBtn.addEventListener("click", (e) => {
        e.preventDefault();
        openModal("order");
    });
}

// Close when clicking the X
modalClose.addEventListener("click", closeModal);

// Close when clicking outside the box
modalOverlay.addEventListener("click", (e) => {
    if (e.target === modalOverlay) closeModal();
});

// Close on Escape key
document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") closeModal();
});