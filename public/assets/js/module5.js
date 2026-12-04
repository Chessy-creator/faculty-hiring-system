document.addEventListener("DOMContentLoaded", function () {
    const scoreInputs = document.querySelectorAll(".criterion-score-input");
    const totalDisplay = document.getElementById("calculatedScore");

    function updateCalculatedTotal() {
        let total = 0;
        scoreInputs.forEach(input => {
            const val = parseFloat(input.value);
            if (!isNaN(val)) {
                total += val;
            }
        });
        if (totalDisplay) {
            totalDisplay.textContent = total.toFixed(2);
        }
    }

    scoreInputs.forEach(input => {
        input.addEventListener("input", function () {
            const max = parseFloat(this.getAttribute("data-max"));
            if (parseFloat(this.value) > max) {
                alert(`Score cannot exceed maximum allowed criterion score of ${max}`);
                this.value = max;
            }
            updateCalculatedTotal();
        });
    });
});