function showLogin() {
  document.getElementById("login").classList.add("active");
  document.getElementById("register").classList.remove("active");
  document.getElementById("btn").style.left = "0";
}

function showRegister() {
  document.getElementById("register").classList.add("active");
  document.getElementById("login").classList.remove("active");
  document.getElementById("btn").style.left = "50%";
}

window.onload = showLogin;
