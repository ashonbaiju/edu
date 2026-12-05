import pandas as pd
import numpy as np
import matplotlib.pyplot as plt
import joblib

from sklearn.model_selection import train_test_split

from sklearn.ensemble import (
    RandomForestRegressor,
    GradientBoostingRegressor
)

from xgboost import XGBRegressor

from sklearn.metrics import (
    mean_absolute_error,
    mean_squared_error,
    r2_score
)


# ----------------------------------
# 1. LOAD DATASET
# ----------------------------------

df = pd.read_csv("student_performance_30000_rows.csv")

print("\nDATASET LOADED SUCCESSFULLY")
print("Total Rows:", len(df))
print("\n", df.head())


# ----------------------------------
# 2. SELECT INPUT AND OUTPUT
# ----------------------------------

X = df[
    [
        "assignment_mark_out_of_10",
        "exam_mark_percent",
        "attention_score_percent",
        "attendance_percent"
    ]
]

y = df["predicted_performance_percent"]


# ----------------------------------
# 3. SPLIT DATASET
# ----------------------------------

X_train, X_test, y_train, y_test = train_test_split(
    X,
    y,
    test_size=0.20,
    random_state=42
)

print("\nTraining Records:", len(X_train))
print("Testing Records:", len(X_test))


# ----------------------------------
# 4. CREATE MODELS
# ----------------------------------

models = {

    "Random Forest": RandomForestRegressor(
        n_estimators=200,
        max_depth=None,
        random_state=42,
        n_jobs=-1
    ),

    "Gradient Boosting": GradientBoostingRegressor(
        n_estimators=150,
        learning_rate=0.05,
        max_depth=3,
        random_state=42
    ),

    "XGBoost": XGBRegressor(
        n_estimators=200,
        learning_rate=0.05,
        max_depth=5,
        random_state=42,
        objective="reg:squarederror",
        n_jobs=-1
    )
}


# ----------------------------------
# 5. TRAIN AND EVALUATE MODELS
# ----------------------------------

results = []
trained_models = {}

for name, model in models.items():

    print("\nTraining:", name)

    model.fit(X_train, y_train)

    predictions = model.predict(X_test)

    # Evaluation metrics
    mae = mean_absolute_error(y_test, predictions)

    mse = mean_squared_error(y_test, predictions)

    rmse = np.sqrt(mse)

    r2 = r2_score(y_test, predictions)

    # R2 percentage (not conventional accuracy)
    r2_percentage = r2 * 100

    results.append({
        "Model": name,
        "R2 Score (%)": round(r2_percentage, 2),
        "MAE": round(mae, 2),
        "RMSE": round(rmse, 2)
    })

    trained_models[name] = model

    print("R2 Score:", round(r2_percentage, 2), "%")
    print("MAE:", round(mae, 2))
    print("RMSE:", round(rmse, 2))


# ----------------------------------
# 6. MODEL COMPARISON
# ----------------------------------

result_df = pd.DataFrame(results)

result_df = result_df.sort_values(
    by="R2 Score (%)",
    ascending=False
)

print("\n================================")
print("     MODEL COMPARISON")
print("================================")

print(result_df.to_string(index=False))


# Save comparison results
result_df.to_csv("model_comparison_results.csv", index=False)


# ----------------------------------
# 7. FIND BEST MODEL
# ----------------------------------

best_model_name = result_df.iloc[0]["Model"]

best_model = trained_models[best_model_name]

print("\n================================")
print("       BEST MODEL")
print("================================")

print("Best Model:", best_model_name)

print(
    "R2 Score:",
    result_df.iloc[0]["R2 Score (%)"],
    "%"
)

print("MAE:", result_df.iloc[0]["MAE"])

print("RMSE:", result_df.iloc[0]["RMSE"])


# ----------------------------------
# 8. SAVE BEST MODEL
# ----------------------------------

joblib.dump(
    best_model,
    "best_student_performance_model.pkl"
)

print("\nBest Model Saved Successfully!")


# ----------------------------------
# 9. PREDICT NEW STUDENT
# ----------------------------------

print("\n================================")
print("   NEW STUDENT PREDICTION")
print("================================")

assignment = float(input("Assignment Mark (0-10): "))

exam = float(input("Exam Mark (0-100): "))

attention = float(input("Live Attention Score (0-100): "))

attendance = float(input("Attendance (0-100): "))


# Validate input
if not (0 <= assignment <= 10):
    raise ValueError("Assignment mark must be between 0 and 10.")

if not all(0 <= mark <= 100 for mark in
           [exam, attention, attendance]):
    raise ValueError("Exam, live attention score and attendance must be 0-100.")


new_student = pd.DataFrame([{
    "assignment_mark_out_of_10": assignment,
    "exam_mark_percent": exam,
    "attention_score_percent": attention,
    "attendance_percent": attendance
}])


prediction = best_model.predict(new_student)[0]

prediction = np.clip(prediction, 0, 100)


print("\nSTUDENT PERFORMANCE RESULT")

print("Predicted Performance:", round(prediction, 2), "%")


if prediction >= 80:
    print("Grade: Excellent")

elif prediction >= 60:
    print("Grade: Good")

elif prediction >= 40:
    print("Grade: Average")

else:
    print("Grade: Needs Improvement")