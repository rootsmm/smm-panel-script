// shows the price while the quantity is typed
const quantity = document.querySelector("[data-rate]");
const show = () => {
  const micro = Math.ceil(quantity.dataset.rate * quantity.value / 1000);
  document.getElementById("total").textContent = quantity.value ? "Total: $" + (micro / 1e6).toFixed(micro % 10000 ? 4 : 2) : "";
};
quantity.addEventListener("input", show);
show(); // the browser may have kept a value, or somebody typed before this file arrived
